<?php

namespace Tests\Feature\TeamEvents;

use App\Models\RaceEvent;
use App\Models\RaceEventEntry;
use App\Models\StintPlan;

class StintHandoffTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    private RaceEventEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = RaceEvent::factory()->open()->create();
        $slot = $this->event->slots->first();
        $this->event->update(['status' => 'closed', 'confirmed_slot_id' => $slot->id]);
        $this->entry = $this->event->entries()->create(['name' => 'Car 1', 'race_event_class_id' => $this->event->classes->first()->id, 'car' => 'Ferrari 296 GT3']);
        $this->select('2000', 'Alex', 'reserve');
        $this->select('2001', 'Sam', 'driver');
        $this->select('2002', 'Sam', 'driver');
    }

    public function test_a_plan_is_started_once_with_only_what_the_event_knows(): void
    {
        $this->start()->assertRedirect(route('team.manage.stint-plan', [$this->event, $this->entry->id]));
        $this->start()->assertSessionHasNoErrors();

        $stored = StintPlan::sole();
        $this->assertSame($stored->id, $this->entry->fresh()->stint_plan_id);
        $this->assertSame([
            'event' => '6 Hours of Spa', 'sim' => 'iRacing', 'car' => 'Ferrari 296 GT3', 'class' => 'GT3', 'track' => 'Spa-Francorchamps',
            'race_date' => '2026-10-08', 'start_time' => '13:00', 'race_mins' => 360, 'drivers' => ['Sam', 'Sam (2)', 'Alex'],
            'availability' => [], 'availability_submitted' => [], 'schedule' => [],
        ], array_replace(array_flip(['event', 'sim', 'car', 'class', 'track', 'race_date', 'start_time', 'race_mins', 'drivers', 'availability', 'availability_submitted', 'schedule']), $stored->plan));

        $this->signedInAs(self::MANAGER)->get(route('team.manage.stint-plan', [$this->event, $this->entry->id]))->assertOk()
            ->assertSee('planner-handoff')->assertSee($stored->token)->assertSee('2026-10-08T12:00:00Z');
    }

    public function test_the_linked_plan_still_publishes_and_shares_as_usual(): void
    {
        $this->start();
        $stored = StintPlan::sole();
        $this->get(route('stint-availability', $stored->availability_token))->assertOk()->assertSee('6 Hours of Spa');
        $this->get(route('stint-overlay', $stored->token))->assertOk();

        config()->set('services.stint_planner.share_key', 'key');
        $plan = ['lap_secs' => 138, 'fuel_per_lap' => 4, 'fuel_unit' => 'L', 'capacity' => 100, 'schedule' => [[
            'stint' => 1, 'start' => '2026-10-08T12:00:00Z', 'end' => '2026-10-08T13:00:00Z', 'start_label' => 'a', 'end_label' => 'b',
            'drive_mins' => 60, 'laps' => 26, 'fuel' => 100, 'start_target' => 100,
        ]]] + $stored->plan;
        $this->postJson(route('stint-planner.publish'), ['share_key' => 'key', 'plan_token' => $stored->token, 'plan' => $plan])
            ->assertOk()->assertJsonPath('token', $stored->token);
        $this->assertDatabaseCount('stint_plans', 1);
    }

    public function test_unsuitable_events_are_explained(): void
    {
        foreach (['simulator' => 'Assetto Corsa Competizione', 'race_type' => 'sprint', 'confirmed_slot_id' => null, 'status' => 'cancelled'] as $field => $value) {
            $original = $this->event->getRawOriginal($field);
            $this->event->update([$field => $value]);
            $this->start()->assertSessionHasErrors('line_up');
            $this->event->update([$field => $original]);
        }
        $this->event->selections()->update(['withdrawn_at' => now()]);
        $this->start()->assertSessionHasErrors('line_up');
        $this->assertDatabaseCount('stint_plans', 0);
    }

    public function test_only_managers_can_start_or_open_a_linked_plan(): void
    {
        $url = route('team.manage.stint-plan', [$this->event, $this->entry->id]);
        $this->signedInAs(self::DRIVER)->post($url)->assertForbidden();
        $this->signedInAs(self::DRIVER)->get($url)->assertForbidden();
        $this->signedInAs(self::MANAGER)->get($url)->assertNotFound();
        $this->signedInAs(self::MANAGER)->post(route('team.manage.stint-plan', [RaceEvent::factory()->create(), $this->entry->id]))->assertNotFound();
        $this->get(route('stint-planner'))->assertOk()->assertDontSee('planner-handoff');
    }

    private function start()
    {
        return $this->signedInAs(self::MANAGER)->post(route('team.manage.stint-plan', [$this->event, $this->entry->id]));
    }

    private function select(string $id, string $name, string $role): void
    {
        $this->event->selections()->create(['discord_user_id' => $id, 'discord_name' => $name, 'role' => $role, 'race_event_entry_id' => $this->entry->id]);
    }
}
