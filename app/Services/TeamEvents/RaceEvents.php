<?php

namespace App\Services\TeamEvents;

use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Creates events and moves them through their lifecycle. Callers are responsible for authorisation. */
class RaceEvents
{
    public function createDraft(RaceEventData $data, Actor $actor): RaceEvent
    {
        return DB::transaction(function () use ($data, $actor) {
            $event = RaceEvent::create([
                ...$data->attributes,
                'created_by_discord_id' => $actor->discordId,
                'created_by_discord_name' => $actor->name,
            ]);
            $this->syncSlots($event, $data);
            $this->syncClasses($event, $data);

            return $event->refresh();
        });
    }

    public function update(RaceEvent $event, RaceEventData $data, Actor $actor): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) use ($data) {
            if (! $event->isDraft()) {
                $this->refuse('Only a draft can be edited.');
            }

            $event->update($data->attributes);
            $this->syncSlots($event, $data);
            $this->syncClasses($event, $data);
        });
    }

    public function open(RaceEvent $event): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) {
            $this->assertCanOpen($event);
            $event->update(['status' => RaceEventStatus::Open, 'opened_at' => now()]);
        });
    }

    public function close(RaceEvent $event): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) {
            if (! $event->isOpen()) {
                $this->refuse('Only an open poll can be closed.');
            }
            $event->update(['status' => RaceEventStatus::Closed, 'closed_at' => now()]);
        });
    }

    public function cancel(RaceEvent $event): RaceEvent
    {
        return $this->locked($event, function (RaceEvent $event) {
            if ($event->isCancelled()) {
                $this->refuse('This event is already cancelled.');
            }
            $event->update(['status' => RaceEventStatus::Cancelled, 'cancelled_at' => now()]);
        });
    }

    /** Runs $change with the event row locked, so votes and lifecycle changes cannot interleave. */
    private function locked(RaceEvent $event, callable $change): RaceEvent
    {
        return DB::transaction(function () use ($event, $change) {
            $fresh = RaceEvent::query()->lockForUpdate()->findOrFail($event->id);
            $change($fresh);

            return $fresh->refresh();
        });
    }

    private function assertCanOpen(RaceEvent $event): void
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

    /** @return array{added: list<int>, removed: list<int>} */
    private function syncSlots(RaceEvent $event, RaceEventData $data): array
    {
        return $this->sync(
            $event->slots()->withTrashed()->get()->keyBy(fn ($slot) => $slot->starts_at->getTimestamp()),
            collect($data->slots)->keyBy(fn ($instant) => $instant->getTimestamp()),
            fn ($instant) => $event->slots()->create(['starts_at' => $instant]),
        );
    }

    /** @return array{added: list<int>, removed: list<int>} */
    private function syncClasses(RaceEvent $event, RaceEventData $data): array
    {
        return $this->sync(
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
    private function sync(Collection $existing, Collection $wanted, callable $create): array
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
