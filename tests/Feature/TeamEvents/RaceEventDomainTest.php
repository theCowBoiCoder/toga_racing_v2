<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventResponse;
use App\Models\StintPlan;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\RaceEventData;
use App\Services\TeamEvents\RaceEvents;
use App\Services\TeamEvents\Responses;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RaceEventDomainTest extends TestCase
{
    use RefreshDatabase;

    private Actor $manager;

    private Actor $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-01 12:00:00');
        config()->set('team_events.queue_connection', 'sync');
        config()->set('team_events.channels', [['id' => '600', 'label' => 'Race polls']]);
        $this->manager = new Actor('1000', 'Manager');
        $this->driver = new Actor('2000', 'Driver');
    }

    public function test_a_draft_stores_slots_as_utc_with_its_classes(): void
    {
        $event = app(RaceEvents::class)->createDraft(RaceEventData::fromInput($this->input()), $this->manager);

        $this->assertSame(RaceEventStatus::Draft, $event->status);
        $this->assertSame('1000', $event->created_by_discord_id);
        $this->assertSame(['2026-10-24 18:00:00', '2026-11-07 19:00:00'], $event->slots->map(fn ($slot) => $slot->starts_at->format('Y-m-d H:i:s'))->all());
        $this->assertSame(['GT3', 'LMP2'], $event->classes->pluck('name')->all());
        $this->assertSame('2026-10-20 19:00:00', $event->response_deadline_at->format('Y-m-d H:i:s'));
    }

    public function test_one_slot_and_one_class_is_enough(): void
    {
        $event = app(RaceEvents::class)->createDraft(RaceEventData::fromInput($this->input([
            'slots' => [['at' => '2026-10-24 19:00']], 'classes' => ['GT3'], 'response_deadline' => null,
        ])), $this->manager);

        $this->assertCount(1, $event->slots);
        $this->assertNull($event->response_deadline_at);
    }

    public function test_invalid_details_are_rejected_with_field_errors(): void
    {
        foreach ([
            'slots' => ['slots' => []],
            'slots.1.at' => ['slots' => [['at' => '2026-10-24 19:00'], ['at' => '2026-10-24T19:00']]],
            'slots.0.at' => ['slots' => [['at' => '2026-10-25 01:30']]],
            'classes' => ['classes' => [' ']],
            'classes.0' => ['classes' => ['GT3', 'gt3']],
            'simulator' => ['simulator' => 'Mario Kart'],
            'timezone' => ['timezone' => 'Nowhere'],
            'response_deadline' => ['response_deadline' => '2026-10-30 10:00'],
            'required_drivers' => ['required_drivers' => 0],
        ] as $field => $override) {
            try {
                RaceEventData::fromInput($this->input($override));
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());

                continue;
            }
            $this->fail("{$field} should have been rejected.");
        }
    }

    public function test_an_event_round_trips_through_its_edit_input(): void
    {
        $data = RaceEventData::fromInput($this->input(['slots' => [['at' => '2026-10-25 01:30', 'occurrence' => 'second']]]));
        $event = app(RaceEvents::class)->createDraft($data, $this->manager);

        $this->assertEquals($data, RaceEventData::fromInput(RaceEventData::toInput($event)));
    }

    public function test_only_a_future_draft_can_be_published(): void
    {
        $events = app(RaceEvents::class);
        $event = $events->createDraft(RaceEventData::fromInput($this->input()), $this->manager);

        $this->travelTo('2026-10-20 19:00:00');
        $this->assertRefused(fn () => $events->assertCanOpen($event), 'deadline has already passed');
        $this->travelTo('2026-10-24 18:00:00');
        $this->assertRefused(fn () => $events->assertCanOpen($event), 'must be in the future');
        $this->travelTo('2026-10-01 12:00:00');
        $events->assertCanOpen($event);
        $this->assertRefused(fn () => $events->assertCanOpen(RaceEvent::factory()->open()->create()), 'Only a draft');
    }

    public function test_a_driver_has_one_response_per_slot_with_several_classes(): void
    {
        $event = RaceEvent::factory()->open()->create();
        [$first, $second] = $event->slots;
        $classes = $event->classes->pluck('id')->all();

        $this->respond($event, $first->id, Availability::Maybe, $classes);
        $this->respond($event, $second->id, Availability::Available, [$classes[0]]);
        $this->travel(1)->seconds();
        $this->respond($event, $first->id, Availability::Available, null);

        $this->assertDatabaseCount('race_event_responses', 2);
        $response = $first->responses()->sole();
        $this->assertSame(Availability::Available, $response->status);
        $this->assertEqualsCanonicalizing($classes, $response->classes->pluck('id')->all());

        $this->travel(1)->seconds();
        $this->respond($event, $first->id, Availability::Unavailable, null);
        $this->assertCount(0, $response->fresh()->classes);
    }

    public function test_an_older_action_cannot_replace_a_newer_one(): void
    {
        $event = RaceEvent::factory()->open()->create();
        $slot = $event->slots->first();
        $now = (int) now()->getTimestampMs();

        $this->respond($event, $slot->id, Availability::Available, null, $now);
        $this->respond($event, $slot->id, Availability::Unavailable, null, $now - 1);

        $this->assertSame(Availability::Available, $slot->responses()->sole()->status);
    }

    public function test_responses_are_refused_outside_the_rules(): void
    {
        $event = RaceEvent::factory()->open()->create();
        $other = RaceEvent::factory()->open()->create();
        $slot = $event->slots->first();

        $this->assertRefused(fn () => $this->respond($event, $other->slots->first()->id, Availability::Available), 'not part of this event');
        $this->assertRefused(fn () => $this->respond($event, $slot->id, Availability::Available, [$other->classes->first()->id]), 'belong to this event');
        $this->assertRefused(fn () => app(Responses::class)->record($event->id, $slot->id, $this->driver, Availability::Available, null, 99), 'has changed');

        $draft = RaceEvent::factory()->create();
        $this->assertRefused(fn () => $this->respond($draft, $draft->slots->first()->id, Availability::Available), 'closed');

        // The status is still "open" here: the deadline applies on its own.
        $this->travelTo($event->response_deadline_at);
        $this->assertRefused(fn () => $this->respond($event, $slot->id, Availability::Available), 'closed');
        $this->assertDatabaseCount('race_event_responses', 0);
    }

    public function test_the_database_itself_rejects_duplicates_and_cross_event_links(): void
    {
        $event = RaceEvent::factory()->open()->create();
        $other = RaceEvent::factory()->open()->create();
        $response = $this->respond($event, $event->slots->first()->id, Availability::Available);

        $row = ['race_event_id' => $event->id, 'race_event_slot_id' => $event->slots->first()->id, 'discord_user_id' => '2000', 'discord_name' => 'x', 'status' => 'maybe', 'acted_at_ms' => 1];
        $this->assertDatabaseRejects(fn () => RaceEventResponse::create($row));
        $this->assertDatabaseRejects(fn () => RaceEventResponse::create(['race_event_slot_id' => $other->slots->first()->id] + $row));
        $this->assertDatabaseRejects(fn () => DB::table('race_event_response_classes')->insert([
            'race_event_id' => $event->id, 'race_event_response_id' => $response->id, 'race_event_class_id' => $other->classes->first()->id,
        ]));
        $this->assertDatabaseRejects(fn () => $event->slots()->create(['starts_at' => $event->slots->first()->starts_at]));
    }

    public function test_the_migration_reverses_without_touching_other_records(): void
    {
        StintPlan::create(['token' => fake()->uuid(), 'plan' => ['event' => 'Keep me']]);
        $migration = require database_path('migrations/2026_12_17_000001_create_race_events_tables.php');

        Schema::withoutForeignKeyConstraints(fn () => $migration->down());
        $this->assertFalse(Schema::hasTable('race_events'));
        $this->assertDatabaseCount('stint_plans', 1);
        $migration->up();
        $this->assertTrue(Schema::hasTable('race_event_response_classes'));
        $this->assertDatabaseCount('stint_plans', 1);
    }

    private function respond(RaceEvent $event, int $slotId, Availability $status, ?array $classIds = null, ?int $at = null): RaceEventResponse
    {
        return app(Responses::class)->record($event->id, $slotId, $this->driver, $status, $classIds, $event->poll_version, $at);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail("Expected a refusal containing: {$message}");
    }

    private function assertDatabaseRejects(callable $action): void
    {
        try {
            DB::transaction($action);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted an invalid record.');
    }

    private function input(array $overrides = []): array
    {
        return $overrides + [
            'name' => '6 Hours of Spa', 'simulator' => 'iRacing', 'race_type' => 'endurance', 'track' => 'Spa-Francorchamps',
            'duration_minutes' => 360, 'timezone' => 'Europe/London', 'required_drivers' => 3,
            'response_deadline' => '2026-10-20 20:00', 'classes' => ['GT3', 'LMP2'], 'discord_channel_id' => '600',
            'slots' => [['at' => '2026-11-07 19:00'], ['at' => '2026-10-24 19:00']],
        ];
    }
}
