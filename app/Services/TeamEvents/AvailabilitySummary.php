<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Models\RaceEvent;
use App\Models\RaceEventSlot;
use Illuminate\Support\Collection;

/** Counts and advice for choosing a date. It suggests; it never confirms anything. */
final readonly class AvailabilitySummary
{
    /** @param Collection<int, SlotSummary> $slots keyed by slot ID, earliest first */
    private function __construct(public RaceEvent $event, public Collection $slots) {}

    /** @param Collection<string, TeamMember>|null $eligible null when the roster is unknown */
    public static function for(RaceEvent $event, ?Collection $eligible = null): self
    {
        $event->loadMissing('slots', 'classes');
        $responses = $event->responses()->valid()->with('classes')->get()->groupBy('race_event_slot_id');

        return new self($event, $event->slots->mapWithKeys(function (RaceEventSlot $slot) use ($responses, $eligible) {
            $answers = $responses->get($slot->id, collect());

            return [$slot->id => new SlotSummary($slot, $answers, $eligible?->except($answers->pluck('discord_user_id')->all()))];
        }));
    }

    /** @return Collection<int, SlotSummary> the best-attended dates: several when tied, none when nobody is available */
    public function best(): Collection
    {
        $score = fn (SlotSummary $slot) => [$slot->count(Availability::Available), $slot->count(Availability::Maybe)];
        $top = $this->slots->map($score)->max();

        return $top === null || $top[0] === 0 ? collect() : $this->slots->filter(fn (SlotSummary $slot) => $score($slot) === $top);
    }

    /** @return list<string> plain-language advice, including what is not known */
    public function advice(): array
    {
        $best = $this->best();
        if ($best->isEmpty()) {
            return ['Nobody is available for any date yet.', ...$this->uncertainty($this->slots)];
        }

        $first = $best->first();
        $available = $first->count(Availability::Available);
        $numbers = "{$available} available and {$first->count(Availability::Maybe)} maybe";
        $dates = $best->map(fn (SlotSummary $slot) => $this->event->formatLocal($slot->slot->starts_at));
        $lines = [$best->count() > 1
            ? "Tied on {$numbers}: {$dates->implode(' / ')}."
            : "Best attended: {$dates->first()}, with {$numbers}."];

        $needed = $this->event->required_drivers;
        if ($needed && $available < $needed) {
            $lines[] = 'That is '.($needed - $available)." short of the {$needed} drivers needed.";
        }
        foreach ($this->event->classes as $class) {
            if ($best->every(fn (SlotSummary $slot) => $slot->classCount($class->id, Availability::Available) === 0)) {
                $lines[] = "No available driver has picked {$class->name}.";
            }
        }

        return [...$lines, ...$this->uncertainty($best)];
    }

    /** @param Collection<int, SlotSummary> $slots */
    private function uncertainty(Collection $slots): array
    {
        if ($slots->contains(fn (SlotSummary $slot) => $slot->missing === null)) {
            return ['The team list could not be loaded, so drivers who have not answered are not shown.'];
        }
        $waiting = $slots->max(fn (SlotSummary $slot) => $slot->missing->count()) ?? 0;

        return $waiting ? ["Up to {$waiting} eligible ".str('driver')->plural($waiting).' still to answer, so this could change.'] : [];
    }
}
