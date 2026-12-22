<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Jobs\SyncTeamChannel;
use App\Models\RaceEvent;
use App\Models\RaceEventEntry;
use App\Models\RaceEventNotice;
use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\Responses;
use App\Services\TeamEvents\TeamChannels;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class TeamChannelTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    /** @var array<string, array> the fake server's channels */
    private array $channels = ['600' => ['id' => '600', 'type' => 0, 'parent_id' => '650']];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('team_events.team_channels_enabled', true);
        $this->members['2002'] = [self::DRIVER_ROLE];
        $this->event = RaceEvent::factory()->open()->create();
        $slot = $this->event->slots->first()->id;
        foreach (['2000' => Availability::Available, '2001' => Availability::Available, '2002' => Availability::Maybe] as $id => $answer) {
            app(Responses::class)->record($this->event->id, $slot, new Actor((string) $id, "Member {$id}"), $answer, null, 1);
        }
        $this->event->update(['status' => 'closed', 'confirmed_slot_id' => $slot]);
        $this->discord = $this->server(...);
    }

    public function test_a_team_is_created_with_available_drivers_and_a_private_channel_beside_the_simulators(): void
    {
        $this->createTeam()->assertSessionHasNoErrors()
            ->assertSessionHas('team_status', 'Team created. Telling 1 driver privately. Its Discord channel is being created.');

        $entry = $this->event->entries()->sole();
        $this->assertSame(['07', 'Toga Red', 'Ferrari 296 GT3', '9000'], [$entry->number, $entry->name, $entry->car, $entry->channel_id]);
        $this->assertSame(['2000'], $entry->selections()->active()->pluck('discord_user_id')->all());
        $this->assertStringContainsString('07 Toga Red', RaceEventNotice::where('discord_user_id', '2000')->sole()->body);

        $created = $this->discordCalls('POST', '#/guilds/900/channels$#');
        $this->assertCount(1, $created);
        $this->assertSame(['07-toga-red-6-hours-of-spa', 0, '650'], [$created[0]['name'], $created[0]['type'], $created[0]['parent_id']]);
        $overwrites = collect($created[0]['permission_overwrites'])->keyBy('id');
        $this->assertSame('1024', $overwrites[self::GUILD]['deny'], 'Hidden from everyone else.');
        $this->assertEqualsCanonicalizing([self::GUILD, '555', self::MANAGER_ROLE], $overwrites->keys()->map(strval(...))->all());
        $this->assertSame(['2000'], $this->inside('9000'));
    }

    public function test_the_simulators_own_channel_decides_the_category(): void
    {
        config()->set('team_events.channels', [['id' => '601', 'label' => $this->event->simulator]]);
        $this->channels['601'] = ['id' => '601', 'type' => 0, 'parent_id' => '651'];
        $this->createTeam();
        $this->assertSame('651', $this->discordCalls('POST', '#/guilds/900/channels$#')[0]['parent_id']);
    }

    public function test_only_drivers_who_can_race_are_offered_or_accepted(): void
    {
        $page = $this->manage()->assertOk()->getContent();
        preg_match_all('/name="entry_drivers\[\]" value="(\d+)"/', $page, $offered);
        $this->assertSame(['2000', '2001'], $offered[1]);

        $this->createTeam(['entry_drivers' => ['2000', '2002']])->assertSessionHasErrors('line_up');
        $this->assertDatabaseCount('race_event_entries', 0);
        $this->assertDatabaseCount('race_event_selections', 0);
        $this->assertSame([], $this->discordCalls('POST', '#/channels$#'));

        $this->createTeam();
        preg_match_all('/name="entry_drivers\[\]" value="(\d+)"/', $this->manage()->getContent(), $offered);
        $this->assertSame(['2001'], $offered[1], 'Someone already in a team is not offered again.');
        $this->manage()->assertSee('Member 2000: waiting to confirm');
    }

    public function test_team_details_are_checked(): void
    {
        foreach (['', '1234', '4a', '-1'] as $number) {
            $this->createTeam(['entry_number' => $number])->assertSessionHasErrors('entry_number');
        }
        $this->createTeam(['entry_car' => ''])->assertSessionHasErrors('entry_car');
        $this->createTeam(['line_up_version' => 9])->assertSessionHasErrors('line_up');
        $this->createTeam()->assertSessionHasNoErrors();
        $this->createTeam(['entry_name' => 'Toga Blue', 'entry_drivers' => []])->assertSessionHasErrors(['line_up' => 'Number 07 is already used in this event.']);
        $this->assertDatabaseCount('race_event_entries', 1);
    }

    public function test_access_follows_the_line_up_and_leaves_guests_alone(): void
    {
        $this->createTeam();
        $this->createTeam(['entry_name' => 'Toga Blue', 'entry_number' => '8', 'entry_drivers' => ['2001'], 'line_up_version' => 2])->assertSessionHasNoErrors();
        [$red, $blue] = $this->event->entries()->get()->all();
        $this->channels[$red->channel_id]['permission_overwrites'][] = ['id' => '4000', 'type' => 1];

        $this->signedInAs(self::MANAGER)->put(route('team.manage.line-up', $this->event), [
            'line_up_version' => 3, 'drivers' => ['2000' => ['place' => "reserve:{$blue->id}"]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['4000'], $this->inside($red->channel_id), 'Moving to another team removes access to the old one.');
        $this->assertSame(['2000', '2001'], $this->inside($blue->channel_id));

        $this->signedInAs('2001')->post(route('team.events.place', $this->event), ['answer' => 'withdraw'])->assertSessionHasNoErrors();
        $this->assertSame(['2000'], $this->inside($blue->channel_id));
    }

    public function test_a_lost_reply_is_recovered_without_a_second_channel(): void
    {
        $this->createTeam(['entry_channel' => null]);
        $entry = $this->event->entries()->sole();
        $entry->update(['channel_requested_at' => now()]);
        $this->discord = function (Request $request) {
            $reply = $this->server($request);

            return $request->method() === 'POST' && str_ends_with($request->url(), '/channels') ? Http::response([], 502) : $reply;
        };
        $this->assertThrows(fn () => app(TeamChannels::class)->sync($entry->id), DiscordApiException::class);

        $this->discord = $this->server(...);
        app(TeamChannels::class)->sync($entry->id);
        $this->assertSame('9000', $entry->fresh()->channel_id);
        $this->assertCount(1, $this->discordCalls('POST', '#/guilds/900/channels$#'));
    }

    public function test_failures_are_shown_and_can_be_retried(): void
    {
        $this->discord = fn (Request $request) => $request->method() === 'POST' ? Http::response(['message' => 'Missing Permissions'], 403) : $this->server($request);
        $this->createTeam()->assertSessionHasNoErrors();
        $this->manage()->assertSee('Missing Permissions')->assertSee('Try channel again');

        $this->discord = $this->server(...);
        $entry = $this->event->entries()->sole();
        $this->signedInAs(self::MANAGER)->post(route('team.manage.entries.channel', [$this->event, $entry->id]))->assertSessionHasNoErrors();
        $this->assertSame(['9000', null], [$entry->fresh()->channel_id, $entry->fresh()->channel_error]);

        $this->discord = fn (Request $request) => str_ends_with($request->url(), '/channels/9000') ? Http::response(['retry_after' => 4], 429) : null;
        $job = (new SyncTeamChannel($entry->id))->withFakeQueueInteractions();
        $job->handle(app(TeamChannels::class));
        $job->assertReleased(delay: 4);
    }

    public function test_a_channel_deleted_in_discord_is_not_brought_back_uninvited(): void
    {
        $this->createTeam();
        $entry = $this->event->entries()->sole();
        unset($this->channels['9000']);
        app(TeamChannels::class)->sync($entry->id);
        app(TeamChannels::class)->sync($entry->id);
        $this->assertCount(1, $this->discordCalls('POST', '#/guilds/900/channels$#'));
        $this->manage()->assertSee('no longer exists in Discord')->assertSee('Create channel');
    }

    public function test_removing_a_team_keeps_its_channel(): void
    {
        $this->createTeam(['entry_drivers' => []]);
        $this->signedInAs(self::MANAGER)->delete(route('team.manage.entries.destroy', [$this->event, RaceEventEntry::sole()->id]))
            ->assertSessionHas('team_status', 'Team removed. Its channel is still in Discord. Delete it there if you no longer need it.');
        $this->assertSame([], $this->discordCalls('DELETE', '#/channels/9000$#'));
    }

    public function test_channels_are_optional_and_manager_only(): void
    {
        config()->set('team_events.team_channels_enabled', false);
        $this->manage()->assertOk()->assertDontSee('name="entry_channel"', false);
        $this->createTeam()->assertSessionHasErrors('line_up');
        $this->assertDatabaseCount('race_event_entries', 0);
        $this->createTeam(['entry_channel' => null])->assertSessionHasNoErrors();
        $entry = $this->event->entries()->sole();
        $this->signedInAs(self::DRIVER)->post(route('team.manage.entries.channel', [$this->event, $entry->id]))->assertForbidden();
        $this->signedInAs(self::DRIVER)->post(route('team.manage.entries.store', $this->event), [])->assertForbidden();
        $this->assertNull($entry->fresh()->channel_requested_at);
    }

    private function createTeam(array $changes = [])
    {
        return $this->signedInAs(self::MANAGER)->post(route('team.manage.entries.store', $this->event), $changes + [
            'entry_name' => 'Toga Red',
            'entry_number' => '07',
            'entry_class_id' => $this->event->classes->first()->id,
            'entry_car' => 'Ferrari 296 GT3',
            'entry_drivers' => ['2000'],
            'entry_channel' => '1',
            'line_up_version' => 1,
        ]);
    }

    private function manage()
    {
        return $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event));
    }

    /** @return list<string> people let into a channel, other than the bot */
    private function inside(string $channelId): array
    {
        return collect($this->channels[$channelId]['permission_overwrites'])->where('type', 1)->pluck('id')->reject('555')->sort()->values()->all();
    }

    /** Remembers channels and who is let into them, as Discord does. */
    private function server(Request $request)
    {
        $path = str_replace('https://discord.com/api/v10/', '', strtok($request->url(), '?'));
        if ($path === 'guilds/900/channels') {
            if ($request->method() === 'GET') {
                return Http::response(array_values($this->channels));
            }
            $id = (string) (8999 + count($this->channels) + (isset($this->channels['601']) ? -1 : 0));

            return Http::response($this->channels[$id] = ['id' => $id] + $request->data(), 201);
        }
        if (! preg_match('#^channels/(\d+)(?:/permissions/(\d+))?$#', $path, $matches)) {
            return null;
        }
        [, $id, $person] = $matches + [2 => null];
        if (! isset($this->channels[$id])) {
            return Http::response(['message' => 'Unknown Channel'], 404);
        }
        if ($person !== null) {
            $others = array_filter($this->channels[$id]['permission_overwrites'], fn (array $overwrite) => $overwrite['id'] !== $person);
            $this->channels[$id]['permission_overwrites'] = array_values($request->method() === 'PUT' ? [...$others, ['id' => $person] + $request->data()] : $others);

            return Http::response(null, 204);
        }

        return Http::response($this->channels[$id]);
    }
}
