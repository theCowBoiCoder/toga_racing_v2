<?php

namespace App\Services\TeamEvents;

use App\Models\RaceEvent;
use App\Models\RaceEventEntry;
use App\Models\RaceEventSelection;
use App\Models\StintPlan;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Starts a stint plan for one confirmed car. Fills in only what the event knows; lap
 * time, fuel and the rest are left blank for the planner to ask for.
 */
class StintHandoff
{
    /** Event simulator => stint planner simulator. A renamed simulator is recognised by its original name. */
    private const SIMULATORS = ['iRacing' => 'iRacing', 'Le Mans Ultimate' => 'LMU'];

    private const MAX_DRIVERS = 20;

    public function __construct(private readonly RaceEvents $events, private readonly SimulatorSettings $simulators) {}

    /** Null when a plan can be started, otherwise why not. */
    public function obstacle(RaceEvent $event): ?string
    {
        return match (true) {
            $event->isCancelled() => 'This event has been cancelled.',
            ! $event->confirmedSlot => 'Confirm a date first.',
            $event->race_type !== 'endurance' => 'Stint plans are for endurance races.',
            $this->plannerSimulator($event) === null => "The stint planner does not support {$event->simulator} yet.",
            default => null,
        };
    }

    /** Returns the car's existing plan if it already has one. */
    public function start(RaceEvent $event, int $entryId, Actor $actor): StintPlan
    {
        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($entryId, $actor) {
            $entry = $event->entries()->with('raceClass')->findOrFail($entryId);
            if ($entry->stint_plan_id) {
                return StintPlan::findOrFail($entry->stint_plan_id);
            }
            if ($obstacle = $this->obstacle($event)) {
                $this->refuse($obstacle);
            }
            $drivers = $this->drivers($entry);
            if ($drivers === []) {
                $this->refuse('Choose at least one driver for this car first.');
            }

            $start = $event->local($event->confirmedSlot->starts_at);
            $plan = StintPlan::create([
                'token' => (string) Str::uuid(),
                'availability_token' => (string) Str::uuid(),
                'plan' => [
                    'event' => mb_substr($event->name.($event->entries()->count() > 1 ? " · {$entry->name}" : ''), 0, 160),
                    'sim' => $this->plannerSimulator($event),
                    'car' => (string) $entry->car,
                    'class' => $entry->raceClass->name,
                    'track' => $event->track,
                    'race_date' => $start->format('Y-m-d'),
                    'start_time' => $start->format('H:i'),
                    'race_mins' => $event->duration_minutes,
                    'drivers' => $drivers,
                    // When each driver can be in the car is asked in the planner; the poll only covers the date.
                    'availability' => [],
                    'availability_submitted' => [],
                    'schedule' => [],
                ],
            ]);
            $entry->update(['stint_plan_id' => $plan->id]);
            $this->events->audit($event, 'stint_plan_started', $actor, ['car' => $entry->name]);

            return $plan;
        });
    }

    /** @return array<string, mixed> what the planner page needs to open this plan */
    public function forPlanner(RaceEvent $event, StintPlan $plan): array
    {
        return [
            'token' => $plan->token,
            // An exact instant: the planner works in the browser's own timezone.
            'starts_at' => $event->confirmedSlot?->starts_at->toIso8601ZuluString(),
            'plan' => $plan->plan,
            'availability_url' => route('stint-availability', $plan->availability_token),
        ];
    }

    private function plannerSimulator(RaceEvent $event): ?string
    {
        return self::SIMULATORS[$this->simulators->find($event->simulator)?->original_name ?? $event->simulator] ?? null;
    }

    /** @return list<string> drivers first, then reserves, with namesakes told apart because the planner goes by name */
    private function drivers(RaceEventEntry $entry): array
    {
        $names = [];
        $selections = $entry->selections()->active()->get()
            ->sortBy(fn (RaceEventSelection $selection) => [$selection->role !== RaceEventSelection::DRIVER, $selection->discord_name]);
        foreach ($selections->take(self::MAX_DRIVERS) as $selection) {
            $name = $selection->discord_name;
            for ($copy = 2; in_array($name, $names, true); $copy++) {
                $name = mb_substr($selection->discord_name, 0, 110)." ({$copy})";
            }
            $names[] = $name;
        }

        return $names;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['line_up' => $message]);
    }
}
