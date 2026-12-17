<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Jobs\SyncRaceEventMessage;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\AvailabilitySummary;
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

    public function test_a_vote_updates_the_message_with_totals_but_no_names(): void
    {
        $this->answer('2000', $this->event->slots->first()->id, Availability::Available, [$this->event->classes->first()->id]);

        $edit = $this->discordCalls('PATCH', self::MESSAGE)[0];
        $this->assertStringContainsString('✅ 1 · 🤔 0 · ❌ 0', $edit['embeds'][0]['fields'][0]['value']);
        $this->assertStringContainsString('GT3 1 · LMP2 0', $edit['embeds'][0]['fields'][0]['value']);
        $this->assertStringNotContainsString('Member', json_encode($edit->data()));
        $this->assertArrayNotHasKey('content', $edit->data());
        $this->assertSame($this->event->fresh()->content_version, $this->event->fresh()->synced_version);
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
