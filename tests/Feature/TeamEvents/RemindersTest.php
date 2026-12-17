<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Jobs\SendRaceEventNotice;
use App\Models\RaceEvent;
use App\Models\RaceEventNotice;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\Notices;
use App\Services\TeamEvents\Responses;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class RemindersTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('team_events.reminder_hours', 24);
        $this->event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
        $this->members['2002'] = [self::DRIVER_ROLE];
    }

    public function test_only_eligible_drivers_with_something_left_to_answer_are_reminded(): void
    {
        $this->answerEverything('2000');
        $this->answer('2001', $this->event->slots->first()->id);

        $this->remind()->assertSessionHas('team_status', 'Reminding 2 drivers.');
        $this->assertSame(['2001', '2002'], $this->reminded());
        $this->assertCount(2, $this->discordCalls('POST', '#users/@me/channels$#'));

        $this->remind()->assertSessionHas('team_status', 'Nobody needs reminding right now.');
        $this->travel(61)->minutes();
        $this->remind()->assertSessionHas('team_status', 'Reminding 2 drivers.');
    }

    public function test_partial_answers_can_be_left_alone(): void
    {
        config()->set('team_events.remind_partial', false);
        $this->answer('2001', $this->event->slots->first()->id);
        $this->remind();
        $this->assertSame(['2000', '2002'], $this->reminded());
    }

    public function test_the_audience_limits_who_is_reminded(): void
    {
        $this->event->update(['audience_role_id' => self::ENDURANCE_ROLE]);
        $this->remind();
        $this->assertSame(['2001'], $this->reminded());
    }

    public function test_deadline_reminders_go_out_once_in_their_window(): void
    {
        $this->travelTo($this->event->response_deadline_at->subHours(24)->subSecond());
        $this->artisan('race-events:send-reminders');
        $this->assertSame([], $this->reminded());

        $this->travel(1)->seconds();
        $this->artisan('race-events:send-reminders')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('race-events:send-reminders');
        $this->assertSame(['2000', '2001', '2002'], $this->reminded());
    }

    public function test_automatic_reminders_skip_new_polls_recent_reminders_and_disabled_settings(): void
    {
        $this->travelTo($this->event->response_deadline_at->subHours(10));
        $this->event->update(['opened_at' => now()->subMinutes(5)]);
        $this->artisan('race-events:send-reminders');
        $this->assertSame([], $this->reminded());

        $this->event->update(['opened_at' => now()->subDays(3)]);
        config()->set('team_events.reminder_hours', 0);
        $this->artisan('race-events:send-reminders');
        $this->assertSame([], $this->reminded());

        config()->set('team_events.reminder_hours', 24);
        $this->remind();
        $this->travel(2)->hours();
        $this->artisan('race-events:send-reminders');
        $this->assertDatabaseCount('race_event_notices', 3);
    }

    public function test_reminders_stop_when_the_poll_closes_or_the_driver_answers_first(): void
    {
        Queue::fake();
        $this->remind();
        $this->answerEverything('2000');
        app(Notices::class)->deliver(RaceEventNotice::where('discord_user_id', '2000')->sole()->id);
        $this->event->update(['status' => RaceEventStatus::Cancelled]);
        app(Notices::class)->deliver(RaceEventNotice::where('discord_user_id', '2001')->sole()->id);

        $this->assertSame(2, RaceEventNotice::where('state', 'skipped')->count());
        $this->assertSame([], $this->discordCalls('POST', '#users/@me/channels$#'));
        $this->remind()->assertSessionHasErrors('event');
    }

    public function test_an_unknown_team_list_reminds_nobody(): void
    {
        $this->discord = fn ($request) => str_contains($request->url(), 'members?') ? Http::response([], 500) : null;
        $this->remind()->assertSessionHasErrors('event');
        $this->assertDatabaseCount('race_event_notices', 0);
    }

    public function test_delivery_waits_for_rate_limits_and_records_failures(): void
    {
        Queue::fake();
        $this->remind();
        $notice = RaceEventNotice::first();
        $this->discord = fn () => Http::response(['retry_after' => 9], 429);
        $job = (new SendRaceEventNotice($notice->id))->withFakeQueueInteractions();
        $job->handle(app(Notices::class));
        $job->assertReleased(delay: 9);
        $this->assertSame('pending', $notice->fresh()->state);

        $this->discord = fn ($request) => $request->method() === 'POST' ? Http::response(['message' => 'Missing Access'], 403) : null;
        app(Notices::class)->deliver($notice->id);
        $this->assertSame('failed', $notice->fresh()->state);
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()->assertSee('Messages that did not arrive');
    }

    public function test_drivers_cannot_send_reminders(): void
    {
        $this->signedInAs(self::DRIVER)->post(route('team.manage.remind', $this->event))->assertForbidden();
    }

    private function remind()
    {
        return $this->signedInAs(self::MANAGER)->post(route('team.manage.remind', $this->event));
    }

    private function reminded(): array
    {
        return RaceEventNotice::where('kind', 'reminder')->orderBy('discord_user_id')->pluck('discord_user_id')->all();
    }

    private function answer(string $driver, int $slotId): void
    {
        app(Responses::class)->record($this->event->id, $slotId, new Actor($driver, "Member {$driver}"), Availability::Unavailable, null, 1);
    }

    private function answerEverything(string $driver): void
    {
        $this->event->slots->each(fn ($slot) => $this->answer($driver, $slot->id));
    }
}
