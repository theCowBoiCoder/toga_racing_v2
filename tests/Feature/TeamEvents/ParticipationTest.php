<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Jobs\RecordEligibleDrivers;
use App\Models\RaceEvent;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\Participation;
use App\Services\TeamEvents\RaceEvents;
use App\Services\TeamEvents\Responses;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class ParticipationTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->members['2002'] = [self::DRIVER_ROLE];
        $this->event = RaceEvent::factory()->open()->create();
        $slot = $this->event->slots->first();
        app(Responses::class)->record($this->event->id, $slot->id, new Actor('2000', 'Member 2000'), Availability::Available, [$this->event->classes->first()->id], 1);
        app(Responses::class)->record($this->event->id, $slot->id, new Actor('2001', 'Member 2001'), Availability::Unavailable, null, 1);
        app(RaceEvents::class)->close($this->event, new Actor('1000', 'Manager'));
        $this->event->refresh()->update(['confirmed_slot_id' => $slot->id]);
        $this->event->selections()->create(['discord_user_id' => '2000', 'discord_name' => 'Member 2000', 'role' => 'reserve']);
    }

    public function test_availability_selection_and_attendance_are_reported_separately(): void
    {
        $this->members['2002'] = [];
        $this->assertSame([
            ['Member 2000', 'Available', 'Reserve', 'Not recorded'],
            ['Member 2001', 'Unavailable', 'Not selected', 'Not recorded'],
            ['Member 2002', 'No answer', 'Not selected', 'Not recorded'],
        ], $this->rows(), 'Someone who could have answered is remembered after losing their role.');

        $this->travelTo($this->event->confirmedSlot->starts_at);
        $this->record(['2000' => 'no', '2002' => 'yes'])->assertSessionHasNoErrors();
        $this->assertSame(['Did not race', 'Not recorded', 'Raced'], array_column($this->rows(), 3));
        $this->assertSame('Member 1000', $this->event->participants()->where('discord_user_id', '2002')->value('attendance_by_name'));
        $this->record(['2000' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Not recorded', $this->rows()[0][3]);
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()->assertSee('Who raced');
    }

    public function test_attendance_needs_a_race_that_has_started_and_a_known_driver(): void
    {
        $this->record(['2000' => 'yes'])->assertSessionHasErrors('attendance');
        $this->travelTo($this->event->confirmedSlot->starts_at);
        $this->record(['2000' => 'yes', '3000' => 'yes'])->assertSessionHasErrors('attendance');
        $this->assertSame(0, $this->event->participants()->whereNotNull('attended')->count());
    }

    public function test_history_can_be_filtered(): void
    {
        $page = fn (array $filters) => $this->signedInAs(self::MANAGER)->get(route('team.manage.participation', $filters))->assertOk();
        $page([])->assertSee('6 Hours of Spa');
        $page(['simulator' => 'Le Mans Ultimate'])->assertSee('No events match');
        $page(['from' => '2026-10-08', 'to' => '2026-10-08'])->assertSee('6 Hours of Spa');
        $page(['from' => '2026-10-09'])->assertSee('No events match');
        $page(['class' => 'GT3'])->assertSee('<th scope="row">Member 2000', false)->assertDontSee('<th scope="row">Member 2001', false);
        $page(['driver' => '2002'])->assertSee('<th scope="row">Member 2002', false)->assertDontSee('<th scope="row">Member 2000', false);
        $page(['driver' => '9999'])->assertSee('No events match');
    }

    public function test_the_export_holds_only_what_is_needed_and_is_safe_to_open(): void
    {
        $this->event->update(['name' => '=HYPERLINK("x")']);
        $this->event->selections()->update(['override_reason' => 'Private reason']);
        $csv = $this->signedInAs(self::MANAGER)->get(route('team.manage.participation.export', ['driver' => '2000']))->assertOk()->streamedContent();

        $lines = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(substr($csv, 3))));
        $this->assertSame(['Event', 'Date', 'Simulator', 'Driver', 'Availability', 'Selection', 'Attendance'], $lines[0]);
        $this->assertSame(["'=HYPERLINK(\"x\")", 'Thu 8 Oct 2026, 13:00 BST', 'iRacing', 'Member 2000', 'Available', 'Reserve', 'Not recorded'], $lines[1]);
        $this->assertCount(2, $lines);
        $this->assertStringNotContainsString('Private reason', $csv);
    }

    public function test_drivers_cannot_see_export_or_record_team_history(): void
    {
        $this->signedInAs(self::DRIVER)->get(route('team.manage.participation'))->assertForbidden();
        $this->signedInAs(self::DRIVER)->get(route('team.manage.participation.export'))->assertForbidden();
        $this->signedInAs(self::DRIVER)->put(route('team.manage.attendance', $this->event), ['attendance' => ['2000' => 'yes']])->assertForbidden();
    }

    public function test_eligible_drivers_are_recorded_at_closing_and_retried_if_discord_is_down(): void
    {
        Queue::fake();
        $event = RaceEvent::factory()->open()->create();
        app(RaceEvents::class)->close($event, Actor::system());
        Queue::assertPushed(RecordEligibleDrivers::class, 1);

        $this->discord = fn () => Http::response([], 500);
        $this->assertThrows(fn () => app(Participation::class)->recordEligible($event->id), RuntimeException::class);
        $this->assertNull($event->fresh()->eligibility_recorded_at);
        $this->signedInAs(self::MANAGER);
        $this->discord = null;
        $this->get(route('team.manage.participation'))->assertOk()->assertSee('may be missing');
    }

    public function test_old_events_are_only_deleted_when_a_limit_is_set(): void
    {
        $entry = $this->event->entries()->create(['name' => 'Car 1', 'race_event_class_id' => $this->event->classes->first()->id]);
        $this->event->selections()->update(['race_event_entry_id' => $entry->id]);
        $this->travel(400)->days();
        $recent = RaceEvent::factory()->create();
        $this->artisan('race-events:prune-history');
        $this->assertDatabaseCount('race_events', 2);

        config()->set('team_events.retention_days', 365);
        $this->artisan('race-events:prune-history')->assertSuccessful();
        $this->assertSame([$recent->id], RaceEvent::pluck('id')->all());
        foreach (['race_event_responses', 'race_event_selections', 'race_event_participants', 'race_event_audits'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    private function rows(): array
    {
        return app(Participation::class)->rows(app(Participation::class)->events([])->sole())
            ->map(fn (array $row) => [$row['driver'], $row['availability'], $row['selection'], $row['attendance']])->all();
    }

    private function record(array $attendance)
    {
        return $this->signedInAs(self::MANAGER)->put(route('team.manage.attendance', $this->event), ['attendance' => $attendance]);
    }
}
