<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Jobs\SyncRaceEventMessage;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\AvailabilitySummary;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\PollSync;
use App\Services\TeamEvents\Responses;
use App\Services\TeamEvents\TeamRoster;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class AvailabilitySummaryTest extends TeamEventsTestCase
{
    private const MESSAGE = '#/channels/600/messages/5000$#';

    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000', 'required_drivers' => 3]);
    }

    public function test_counts_use_the_latest_answers_and_list_who_is_missing(): void
    {
        [$first, $second] = $this->event->slots;
        [$gt3, $lmp2] = $this->event->classes->modelKeys();
        $this->answer('2000', $first->id, Availability::Maybe);
        $this->travel(1)->seconds();
        $this->answer('2000', $first->id, Availability::Available, [$gt3, $lmp2]);
        $this->answer('2001', $first->id, Availability::Unavailable);
        $summary = AvailabilitySummary::for($this->event, app(TeamRoster::class)->eligibleFor($this->event));

        $item = $summary->slots[$first->id];
        $this->assertSame([1, 0, 1], array_map($item->count(...), Availability::cases()));
        $this->assertSame([1, 1], [$item->classCount($gt3, Availability::Available), $item->classCount($lmp2, Availability::Available)]);
        $this->assertCount(0, $item->missing, 'Someone who answered "unavailable" is not missing.');
        $this->assertSame(['2000', '2001'], $summary->slots[$second->id]->missing->keys()->map(strval(...))->all());
        $this->assertSame([$first->id], $summary->best()->keys()->all());
        $this->assertStringContainsString('2 short of the 3 drivers needed', implode(' ', $summary->advice()));
    }

    public function test_ties_and_missing_information_are_stated(): void
    {
        $this->assertStringContainsString('Nobody is available', AvailabilitySummary::for($this->event)->advice()[0]);
        foreach ($this->event->slots as $slot) {
            $this->answer('2000', $slot->id, Availability::Available, [$this->event->classes->first()->id]);
        }
        $advice = implode(' ', AvailabilitySummary::for($this->event)->advice());

        $this->assertStringContainsString('Tied on 1 available', $advice);
        $this->assertStringContainsString('No available driver has picked LMP2', $advice);
        $this->assertStringContainsString('team list could not be loaded', $advice);
    }

    public function test_a_vote_updates_the_message_with_names_and_totals(): void
    {
        $slot = $this->event->slots->first();
        $this->answer('2001', $slot->id, Availability::Unavailable);
        $this->answer('2000', $slot->id, Availability::Available, $this->event->classes->modelKeys());

        $edit = $this->discordCalls('PATCH', self::MESSAGE)[1];
        $this->assertStringEndsWith("\n✅ **1** · Member 2000 (GT3, LMP2)\n❌ **1** · Member 2001\nGT3: 1 · LMP2: 1", $edit['embeds'][0]['fields'][0]['value']);
        $this->assertStringEndsWith("\nNo answers yet", $edit['embeds'][0]['fields'][1]['value']);
        $this->assertArrayNotHasKey('content', $edit->data());
        $this->assertSame($this->event->fresh()->content_version, $this->event->fresh()->synced_version);
    }

    public function test_a_poll_with_one_date_has_a_section_for_each_answer(): void
    {
        [$slot, $other] = $this->event->slots;
        $other->delete();
        $this->answer('2000', $slot->id, Availability::Available, $this->event->classes->modelKeys());
        $this->answer('2001', $slot->id, Availability::Available);
        $this->answer('2002', $slot->id, Availability::Unavailable);

        $fields = collect(app(PollMessage::class)->embed($this->event->refresh(), AvailabilitySummary::for($this->event))['fields'])->pluck('value', 'name');
        $this->assertSame("Member 2000 · GT3, LMP2\nMember 2001", $fields['✅ Available (2)']);
        $this->assertSame(['–', 'Member 2002'], [$fields['🤔 Maybe (0)'], $fields['❌ Unavailable (1)']]);
        $this->assertSame('GT3: 1 · LMP2: 1', $fields['Classes']);
    }

    public function test_names_stay_on_the_message_once_a_date_is_confirmed(): void
    {
        [$first, $second] = $this->event->slots;
        $this->answer('2000', $first->id, Availability::Available);
        $this->answer('2001', $second->id, Availability::Available);
        $this->event->refresh()->update(['status' => 'closed', 'confirmed_slot_id' => $second->id]);

        $fields = app(PollMessage::class)->embed($this->event, AvailabilitySummary::for($this->event))['fields'];
        $this->assertSame('Confirmed date', $fields[0]['name']);
        $this->assertSame('Member 2001', collect($fields)->pluck('value', 'name')['✅ Available (1)']);
        $this->assertStringNotContainsString('Member 2000', json_encode($fields));
    }

    public function test_a_very_busy_poll_still_fits_in_one_discord_message(): void
    {
        $this->event->update(['name' => str_repeat('N', 180), 'track' => str_repeat('T', 160)]);
        foreach (range(3, 10) as $number) {
            $this->event->slots()->create(['starts_at' => now()->addDays(10 + $number)]);
            $this->event->classes()->create(['name' => str_repeat('C', 55).$number]);
        }
        $this->event->refresh();
        foreach ($this->event->slots as $slot) {
            foreach (range(1, 90) as $number) {
                $slot->responses()->create([
                    'race_event_id' => $this->event->id, 'discord_user_id' => (string) (5000 + $number), 'discord_name' => "[Driver] *{$number}* ".str_repeat('x', 80),
                    'status' => Availability::cases()[$number % 3], 'acted_at_ms' => 1,
                ]);
            }
        }

        $assertFits = function () {
            $embed = app(PollMessage::class)->embed($this->event, AvailabilitySummary::for($this->event));
            $this->assertLessThanOrEqual(25, count($embed['fields']));
            $this->assertLessThanOrEqual(1024, max(array_map(fn (array $field) => mb_strlen($field['value']), $embed['fields'])));
            $this->assertLessThanOrEqual(6000, mb_strlen($embed['title'].$embed['description'].$embed['footer']['text']) + array_sum(array_map(fn (array $field) => mb_strlen($field['name'].$field['value']), $embed['fields'])));
            $this->assertMatchesRegularExpression('/\+\d+ more/', json_encode($embed['fields']));
        };
        $assertFits();
        $this->event->update(['status' => 'closed', 'confirmed_slot_id' => $this->event->slots->first()->id]);
        $this->event->refresh();
        $assertFits();
    }

    public function test_quick_votes_share_one_queued_update(): void
    {
        Queue::fake();
        foreach (['2000', '2001'] as $driver) {
            foreach ($this->event->slots as $slot) {
                $this->answer($driver, $slot->id, Availability::Available);
            }
        }
        Queue::assertPushed(SyncRaceEventMessage::class, 1);
        $this->assertSame(4, $this->event->fresh()->content_version);
    }

    public function test_a_change_during_an_update_is_sent_afterwards(): void
    {
        $edits = 0;
        $this->discord = function ($request) use (&$edits) {
            if ($request->method() === 'PATCH' && $edits++ === 0) {
                RaceEvent::whereKey($this->event->id)->increment('content_version');
            }

            return null;
        };
        app(PollSync::class)->push($this->event->id);
        $this->assertSame(2, $edits);
        $this->assertSame(1, $this->event->fresh()->synced_version);
    }

    public function test_discord_failures_are_retried_or_reported(): void
    {
        $this->discord = fn () => Http::response(['retry_after' => 1.2], 429);
        $job = (new SyncRaceEventMessage($this->event->id))->withFakeQueueInteractions();
        $job->handle(app(PollSync::class));
        $job->assertReleased(delay: 2);

        $this->discord = fn () => Http::response([], 503);
        $this->assertThrows(fn () => app(PollSync::class)->push($this->event->id), DiscordApiException::class);

        $this->discord = fn ($request) => $request->method() === 'PATCH' ? Http::response(['message' => 'Unknown Message'], 404) : null;
        app(PollSync::class)->push($this->event->id);
        $this->assertStringContainsString('Unknown Message', $this->event->fresh()->sync_error);
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()->assertSee('Unknown Message');
    }

    public function test_managers_see_names_and_the_page_survives_a_missing_team_list(): void
    {
        $this->answer('2000', $this->event->slots->first()->id, Availability::Available);
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()
            ->assertSee('Member 2000')->assertSee('Member 2001')->assertDontSee('Member 3000')->assertSee('Best attended');

        cache()->flush();
        $this->discord = fn ($request) => str_contains($request->url(), 'guilds/900/members?') ? Http::response(['message' => 'Missing Access'], 403) : null;
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()->assertSee('Team list unavailable');
    }

    private function answer(string $driver, int $slotId, Availability $status, ?array $classes = null): void
    {
        app(Responses::class)->record($this->event->id, $slotId, new Actor($driver, "Member {$driver}"), $status, $classes, 1);
    }
}
