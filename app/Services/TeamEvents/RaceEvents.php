<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Jobs\RecordEligibleDrivers;
use App\Models\RaceEvent;
use App\Models\RaceEventAudit;
use App\Models\RaceEventResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Creates events and moves them through their lifecycle. Callers are responsible for authorisation. */
class RaceEvents
{
    /** Changing any of these changes what drivers agreed to, so every answer has to be given again. */
    private const CHANGES_EVERY_ANSWER = ['simulator', 'track', 'duration_minutes'];

    /** These decide where the poll lives and who sees it, so they are fixed once it is published. */
    private const FIXED_ONCE_OPEN = ['discord_channel_id', 'audience_role_id'];

    public function __construct(private readonly PollSync $sync, private readonly Notices $notices) {}

    public function createDraft(RaceEventData $data, Actor $actor): RaceEvent
    {
        return DB::transaction(function () use ($data, $actor) {
            $event = RaceEvent::create([...$data->attributes, ...$this->creator($actor)]);
            $this->syncSlots($event, $data);
            $this->syncClasses($event, $data);
            $this->audit($event, 'created', $actor);

            return $event->refresh();
        });
    }

    public function update(RaceEvent $event, RaceEventData $data, Actor $actor): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) use ($data, $actor) {
            if ($event->acceptsResponses()) {
                $this->updateOpen($event, $data, $actor);

                return;
            }
            if (! $event->isEditable()) {
                $this->refuse($event->isDraft()
                    ? 'This event is being published. Wait for that to finish before editing it.'
                    : 'Only drafts and open polls can be edited. Duplicate this event to run it again.');
            }

            $event->update($data->attributes);
            $this->syncSlots($event, $data);
            $this->syncClasses($event, $data);
            $this->audit($event, 'edited', $actor);
        });
    }

    public function close(RaceEvent $event, Actor $actor): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) use ($actor) {
            if (! $event->isOpen()) {
                $this->refuse('Only an open poll can be closed.');
            }
            $event->update(['status' => RaceEventStatus::Closed, 'closed_at' => now()]);
            $this->audit($event, 'closed', $actor);
            RecordEligibleDrivers::dispatch($event->id);
            $this->sync->queue($event);
        });
    }

    public function cancel(RaceEvent $event, Actor $actor): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) use ($actor) {
            if ($event->isDraft() && ! $event->isEditable()) {
                $this->refuse('This event is being published. Wait for that to finish before cancelling it.');
            }
            if ($event->isCancelled()) {
                $this->refuse('This event is already cancelled.');
            }
            $event->update(['status' => RaceEventStatus::Cancelled, 'cancelled_at' => now()]);
            $this->audit($event, 'cancelled', $actor);
            $this->sync->queue($event);
            EventThreads::queue($event);

            $expecting = $event->responses()->valid()->where('status', '!=', Availability::Unavailable->value)->pluck('discord_user_id')
                ->merge($event->selections()->active()->pluck('discord_user_id'))->unique();
            foreach ($expecting as $driverId) {
                $this->notices->queue($event, 'cancelled', 'once', $driverId, '**'.PollMessage::text($event->name, 180).'** has been cancelled.');
            }
        });
    }

    /** A fresh draft with the same details and nothing from the original poll: no answers, message or history. */
    public function duplicate(RaceEvent $event, Actor $actor): RaceEvent
    {
        return DB::transaction(function () use ($event, $actor) {
            $copy = RaceEvent::create([
                ...$event->only(['name', 'simulator', 'race_type', 'track', 'duration_minutes', 'timezone', 'response_deadline_at', 'required_drivers', 'discord_channel_id', 'audience_role_id']),
                ...app(SimulatorSettings::class)->routing($event->simulator),
                ...$this->creator($actor),
            ]);
            $copy->slots()->createMany($event->slots->map->only('starts_at')->all());
            $copy->classes()->createMany($event->classes->map->only('name')->all());
            $this->audit($copy, 'created', $actor, ['duplicated_from' => $event->id]);

            return $copy->refresh();
        });
    }

    /** Closes polls whose deadline, or whose last date, has passed. Votes are already refused by then. */
    public function closeExpired(): int
    {
        $due = RaceEvent::where('status', RaceEventStatus::Open)
            ->where(fn ($query) => $query
                ->where('response_deadline_at', '<=', now())
                ->orWhereDoesntHave('slots', fn ($slots) => $slots->where('starts_at', '>', now())))
            ->pluck('id');

        foreach ($due as $id) {
            rescue(fn () => $this->close(RaceEvent::findOrFail($id), Actor::system()));
        }

        return $due->count();
    }

    public function assertCanOpen(RaceEvent $event): void
    {
        if (! $event->isDraft()) {
            $this->refuse('Only a draft can be published.');
        }
        if ($event->slots()->doesntExist() || $event->slots()->where('starts_at', '<=', now())->exists()) {
            $this->refuse('Every date and time must be in the future before the poll can open.');
        }
        if ($event->deadlineHasPassed()) {
            $this->refuse('The response deadline has already passed.');
        }
    }

    /** @param array<string, mixed> $details */
    public function audit(RaceEvent $event, string $action, Actor $actor, array $details = []): void
    {
        RaceEventAudit::create([
            'race_event_id' => $event->id,
            'action' => $action,
            'actor_discord_id' => $actor->discordId,
            'actor_name' => mb_substr($actor->name, 0, 120),
            'details' => $details ?: null,
        ]);
    }

    /** Keeps answers the change does not touch, sets aside the rest and asks those drivers again. */
    private function updateOpen(RaceEvent $event, RaceEventData $data, Actor $actor): void
    {
        $event->fill($data->attributes);
        if ($event->isDirty(self::FIXED_ONCE_OPEN)) {
            $this->refuse('The channel and audience cannot change once a poll is published. Duplicate the event instead.');
        }
        if ($event->deadlineHasPassed()) {
            $this->refuse('The response deadline must be in the future. Close the poll if you want to stop responses now.');
        }
        $changed = array_keys($event->getDirty());
        $event->save();

        $slots = $this->syncSlots($event, $data);
        $classes = $this->syncClasses($event, $data);
        if ($event->slots()->whereKey($slots['added'])->where('starts_at', '<=', now())->exists()) {
            $this->refuse('New dates and times must be in the future.');
        }

        $affected = $event->responses()->whereNull('invalidated_at');
        if (! array_intersect($changed, self::CHANGES_EVERY_ANSWER)) {
            $affected->where(fn ($query) => $query
                ->whereIn('race_event_slot_id', $slots['removed'])
                ->orWhereHas('classes', fn ($class) => $class->withTrashed()->whereIn('race_event_classes.id', $classes['removed'])));
        }
        $driverIds = $affected->get()->each(fn (RaceEventResponse $response) => $response->update(['invalidated_at' => now()]))
            ->pluck('discord_user_id')->unique();

        // Controls already on screen describe the old event, so they must stop working.
        if ($driverIds->isNotEmpty() || Arr::flatten([$slots, $classes]) || array_intersect($changed, self::CHANGES_EVERY_ANSWER)) {
            $event->increment('poll_version');
        }

        $this->audit($event, 'edited', $actor, array_filter([
            'changed' => $changed,
            'dates_added' => count($slots['added']),
            'dates_removed' => count($slots['removed']),
            'classes_added' => count($classes['added']),
            'classes_removed' => count($classes['removed']),
            'drivers_asked_again' => $driverIds->count(),
        ]));
        $this->sync->queue($event);
        foreach ($driverIds as $driverId) {
            $this->notices->queue($event, 'changed', "v{$event->poll_version}", $driverId,
                '**'.PollMessage::text($event->name, 180).'** has changed and at least one of your answers no longer applies. Please check the details and respond again.');
        }
    }

    /** @return array<string, string|null> */
    private function creator(Actor $actor): array
    {
        return ['created_by_discord_id' => $actor->discordId, 'created_by_discord_name' => mb_substr($actor->name, 0, 120)];
    }

    private function locked(RaceEvent $event, callable $change): RaceEvent
    {
        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($change) {
            $change($event);

            return $event->refresh();
        });
    }

    /** @return array{added: list<int>, removed: list<int>} */
    private function syncSlots(RaceEvent $event, RaceEventData $data): array
    {
        return $this->syncRecords(
            $event->slots()->withTrashed()->get()->keyBy(fn ($slot) => $slot->starts_at->getTimestamp()),
            collect($data->slots)->keyBy(fn ($instant) => $instant->getTimestamp()),
            fn ($instant) => $event->slots()->create(['starts_at' => $instant]),
        );
    }

    /** @return array{added: list<int>, removed: list<int>} */
    private function syncClasses(RaceEvent $event, RaceEventData $data): array
    {
        return $this->syncRecords(
            $event->classes()->withTrashed()->get()->keyBy(fn ($class) => mb_strtolower($class->name)),
            collect($data->classes)->keyBy(fn ($name) => mb_strtolower($name)),
            fn ($name) => $event->classes()->create(['name' => $name]),
        );
    }

    /**
     * Retires records no longer wanted and restores or creates the rest, keeping the IDs of unchanged ones.
     *
     * @return array{added: list<int>, removed: list<int>}
     */
    private function syncRecords(Collection $existing, Collection $wanted, callable $create): array
    {
        $added = $removed = [];
        foreach ($wanted as $key => $value) {
            $record = $existing->get($key);
            if (! $record) {
                $added[] = $create($value)->id;
            } elseif ($record->trashed()) {
                $record->restore();
                $added[] = $record->id;
            }
        }
        foreach ($existing as $key => $record) {
            if (! $wanted->has($key) && ! $record->trashed()) {
                $record->delete();
                $removed[] = $record->id;
            }
        }

        return ['added' => $added, 'removed' => $removed];
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['event' => $message]);
    }
}
