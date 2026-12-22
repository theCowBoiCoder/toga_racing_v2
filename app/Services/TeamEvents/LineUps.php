<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventEntry;
use App\Models\RaceEventSelection;
use App\Models\RaceEventSlot;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Confirms a date and decides who drives. Always a manager's explicit choice, never a result of the votes. */
class LineUps
{
    public function __construct(
        private readonly RaceEvents $events,
        private readonly TeamRoster $roster,
        private readonly Notices $notices,
        private readonly PollSync $sync,
        private readonly TeamChannels $channels,
    ) {}

    /** Confirming a date also ends the poll. */
    public function confirm(RaceEvent $event, int $slotId, Actor $actor): void
    {
        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($slotId, $actor) {
            if (! in_array($event->status, [RaceEventStatus::Open, RaceEventStatus::Closed], true)) {
                $this->refuse('Only a published event can be confirmed.');
            }
            $slot = $event->slots()->find($slotId) ?? $this->refuse('That date is not part of this event.');
            if ($slot->hasStarted()) {
                $this->refuse('That date has already passed.');
            }
            if ($event->confirmed_slot_id === $slot->id) {
                $this->refuse('That date is already confirmed.');
            }
            if ($event->selections()->active()->exists()) {
                $this->refuse('Take everyone out of the line-up before changing the date, because drivers were chosen for the current one.');
            }

            if ($event->isOpen()) {
                $this->events->close($event, $actor);
            }
            $event->refresh()->update(['confirmed_slot_id' => $slot->id, 'confirmed_at' => now()]);
            $this->events->audit($event, 'date_confirmed', $actor, ['date' => $event->formatLocal($slot->starts_at)]);
            $this->sync->queue($event);
        });
    }

    /**
     * Adds a car together with its drivers and, if wanted, its Discord channel. All of it happens or none of it does.
     *
     * @param  list<string>  $driverIds  Discord IDs of drivers who said they are available
     * @return int how many drivers are being told
     */
    public function createTeam(RaceEvent $event, string $name, string $number, int $classId, ?string $car, array $driverIds, int $version, bool $withChannel, Actor $actor): int
    {
        $eligible = $driverIds === [] ? null : $this->roster->eligibleFor($event, fresh: true);

        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($name, $number, $classId, $car, $driverIds, $version, $withChannel, $actor, $eligible) {
            $entry = $this->addEntry($event, $name, $classId, $car, $actor, $number);
            $choices = array_fill_keys($driverIds, ['place' => RaceEventSelection::DRIVER.":{$entry->id}", 'reason' => null]);
            $count = $choices === [] ? 0 : $this->apply($event, $choices, $version, $actor, $eligible);
            if ($withChannel) {
                $this->channels->request($event, $entry->id, $actor);
            }

            return $count;
        });
    }

    public function addEntry(RaceEvent $event, string $name, int $classId, ?string $car, Actor $actor, ?string $number = null): RaceEventEntry
    {
        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($name, $classId, $car, $actor, $number) {
            $this->assertCanPlan($event);
            if ($event->classes()->whereKey($classId)->doesntExist()) {
                $this->refuse('Choose a class from this event.');
            }
            if ($event->entries()->where('name', $name)->exists()) {
                $this->refuse('There is already a car with that name.');
            }
            if ($number !== null && $event->entries()->where('number', $number)->exists()) {
                $this->refuse("Number {$number} is already used in this event.");
            }
            $entry = $event->entries()->create(['name' => $name, 'number' => $number, 'race_event_class_id' => $classId, 'car' => $car]);
            $this->events->audit($event, 'car_added', $actor, ['car' => $entry->title()]);

            return $entry;
        });
    }

    public function removeEntry(RaceEvent $event, int $entryId, Actor $actor): RaceEventEntry
    {
        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($entryId, $actor) {
            $this->assertCanPlan($event);
            $entry = $event->entries()->findOrFail($entryId);
            if ($entry->selections()->active()->exists()) {
                $this->refuse('Move the drivers out of that car before removing it.');
            }
            $entry->selections()->update(['race_event_entry_id' => null]);
            $entry->delete();
            $this->events->audit($event, 'car_removed', $actor, ['car' => $entry->title()]);

            return $entry;
        });
    }

    /**
     * Applies a manager's line-up. Drivers not mentioned, or whose place is unchanged, are left alone.
     *
     * @param  array<string, array{place: string, reason: string|null}>  $choices  by Discord ID; a place is
     *                                                                             '', 'reserve', 'reserve:{entry}' or 'driver:{entry}'
     * @return int how many drivers changed and are being told
     */
    public function save(RaceEvent $event, array $choices, int $version, Actor $actor): int
    {
        $eligible = $this->roster->eligibleFor($event, fresh: true);

        return $this->apply($event, $choices, $version, $actor, $eligible);
    }

    /**
     * @param  array<string, array{place: string, reason: string|null}>  $choices
     * @param  Collection<string, TeamMember>|null  $eligible  null when Discord could not say
     */
    private function apply(RaceEvent $event, array $choices, int $version, Actor $actor, ?Collection $eligible): int
    {
        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($choices, $version, $actor, $eligible) {
            $slot = $this->assertCanPlan($event);
            if ($event->line_up_version !== $version) {
                $this->refuse('Someone else changed the line-up while you were editing. Check it and make your changes again.');
            }

            $current = $event->selections()->with('entry.raceClass')->get()->keyBy('discord_user_id');
            $entries = $event->entries()->with('raceClass')->get()->keyBy('id');
            $answers = $slot->responses()->whereNull('invalidated_at')->get()->keyBy('discord_user_id');
            $newVersion = $version + 1;
            $changes = [];

            foreach ($choices as $driverId => $choice) {
                $driverId = (string) $driverId;
                $existing = $current->get($driverId);
                $was = $existing?->place() ?? '';
                if ($choice['place'] === $was) {
                    continue;
                }

                if ($choice['place'] === '') {
                    $existing->update(['removed_at' => now()]);
                    $changes[] = "{$existing->discord_name}: removed";
                    $this->tell($event, $newVersion, $driverId, "You are no longer in the line-up for {$this->title($event, $slot)}.");

                    continue;
                }

                [$role, $entryId] = explode(':', $choice['place'], 2) + [1 => null];
                $entry = $entryId === null ? null : $entries->get((int) $entryId);
                if (! in_array($role, [RaceEventSelection::DRIVER, RaceEventSelection::RESERVE], true)
                    || ($entryId !== null && ! $entry) || ($role === RaceEventSelection::DRIVER && ! $entry)) {
                    $this->refuse('Choose a car from this event for each driver.');
                }
                if ($eligible === null) {
                    $this->refuse('The team list could not be loaded from Discord, so nobody was added. Try again shortly.');
                }
                $member = $eligible->get($driverId) ?? $this->refuse('Everyone in the line-up must currently have a driver role for this event.');

                $answer = $answers->get($driverId)?->status;
                $reason = trim((string) ($choice['reason'] ?? '')) ?: ($was !== '' ? $existing->override_reason : null);
                if ($answer !== Availability::Available && ! $reason) {
                    $this->refuse("{$member->name} ".match ($answer) {
                        Availability::Maybe => 'answered "maybe"',
                        Availability::Unavailable => 'said they are unavailable',
                        default => 'has not answered',
                    }.' for this date. Give a reason to select them anyway.');
                }

                $selection = $event->selections()->updateOrCreate(['discord_user_id' => $driverId], [
                    'discord_name' => mb_substr($member->name, 0, 120),
                    'race_event_entry_id' => $entry?->id,
                    'role' => $role,
                    'override_reason' => $answer === Availability::Available ? null : mb_substr($reason, 0, 300),
                    'acknowledged_at' => null,
                    'withdrawn_at' => null,
                    'removed_at' => null,
                ]);
                $place = $selection->load('entry.raceClass')->describe();
                $changes[] = "{$member->name}: {$place}".($selection->override_reason ? " (override: {$selection->override_reason})" : '');
                $this->tell($event, $newVersion, $driverId, "You are in the line-up for {$this->title($event, $slot)}. Your place: ".PollMessage::text($place, 300).'. Please confirm or withdraw on the event page.');
            }

            if ($changes !== []) {
                $event->update(['line_up_version' => $newVersion]);
                $this->events->audit($event, 'line_up_changed', $actor, ['changes' => $changes]);
                EventThreads::queue($event);
                TeamChannels::queue($event);
            }

            return count($changes);
        });
    }

    /** A selected driver confirms their place or gives it up. */
    public function answer(RaceEvent $event, TeamMember $driver, bool $accepts): void
    {
        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($driver, $accepts) {
            $slot = $this->assertCanPlan($event);
            $selection = $event->selections()->active()->where('discord_user_id', $driver->discordId)->first()
                ?? $this->refuse('You are not in the line-up for this event.');

            $selection->update($accepts ? ['acknowledged_at' => now()] : ['withdrawn_at' => now()]);
            $this->events->audit($event, $accepts ? 'place_accepted' : 'withdrew', $driver->actor());
            if (! $accepts) {
                $event->increment('line_up_version');
                EventThreads::queue($event);
                TeamChannels::queue($event);
                $this->notices->queue($event, 'withdrawal', "v{$event->line_up_version}", $event->created_by_discord_id,
                    PollMessage::text($driver->name)." has withdrawn from {$this->title($event, $slot)}.", mayUseChannel: false);
            }
        });
    }

    private function assertCanPlan(RaceEvent $event): RaceEventSlot
    {
        if ($event->isCancelled()) {
            $this->refuse('This event has been cancelled.');
        }
        $slot = $event->confirmedSlot ?? $this->refuse('Confirm a date before choosing the line-up.');
        if ($slot->hasStarted()) {
            $this->refuse('This race has already started, so the line-up can no longer change.');
        }

        return $slot;
    }

    /** Line-ups are private, so these are never posted in a channel. */
    private function tell(RaceEvent $event, int $version, string $driverId, string $text): void
    {
        $this->notices->queue($event, 'selection', "v{$version}", $driverId, $text, mayUseChannel: false);
    }

    private function title(RaceEvent $event, RaceEventSlot $slot): string
    {
        return '**'.PollMessage::text($event->name, 180)."** on <t:{$slot->starts_at->getTimestamp()}:F>";
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['line_up' => $message]);
    }
}
