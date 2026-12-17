<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Models\RaceEvent;
use App\Models\RaceEventResponse;
use Illuminate\Validation\ValidationException;

/** The only writer of driver responses, shared by Discord and the website. */
class Responses
{
    public function __construct(private readonly PollSync $sync) {}

    /**
     * @param  Availability|null  $status  null changes only the classes of an existing answer
     * @param  list<int>|null  $classIds  null keeps the preferences already saved
     * @param  int  $pollVersion  the version of the poll the driver was looking at
     * @param  int|null  $actedAtMs  when the driver acted; an older action never replaces a newer one
     */
    public function record(
        int $eventId,
        int $slotId,
        Actor $driver,
        ?Availability $status,
        ?array $classIds,
        int $pollVersion,
        ?int $actedAtMs = null,
    ): RaceEventResponse {
        $actedAtMs ??= (int) now()->getTimestampMs();

        return RaceEvent::withLock($eventId, function (RaceEvent $event) use ($slotId, $driver, $status, $classIds, $pollVersion, $actedAtMs) {
            if (! $event->acceptsResponses()) {
                $this->refuse('This poll is closed, so your response was not changed.');
            }
            if ($event->poll_version !== $pollVersion) {
                $this->refuse('This event has changed since you opened it. Check the latest details and respond again.');
            }

            $slot = $event->slots()->find($slotId);
            if (! $slot) {
                $this->refuse('That date and time is not part of this event.');
            }
            if ($slot->hasStarted()) {
                $this->refuse('That date and time has already passed.');
            }

            if ($classIds !== null) {
                $classIds = array_values(array_unique($classIds));
                if ($event->classes()->whereKey($classIds)->count() !== count($classIds)) {
                    $this->refuse('Choose classes that belong to this event.');
                }
            }

            $response = $slot->responses()->where('discord_user_id', $driver->discordId)->first();
            if ($response && $response->acted_at_ms > $actedAtMs) {
                return $response;
            }
            if ($status === null) {
                if (! $response || $response->invalidated_at || $response->status === Availability::Unavailable) {
                    $this->refuse('Choose Available or Maybe first, then pick your classes.');
                }
                $status = $response->status;
            }
            $response ??= $slot->responses()->make(['race_event_id' => $event->id, 'discord_user_id' => $driver->discordId]);

            $response->fill([
                'discord_name' => mb_substr($driver->name, 0, 120),
                'status' => $status,
                'acted_at_ms' => $actedAtMs,
                'invalidated_at' => null,
            ])->save();

            if ($status === Availability::Unavailable) {
                $classIds = [];
            }
            if ($classIds !== null) {
                $response->classes()->syncWithPivotValues($classIds, ['race_event_id' => $event->id]);
            }
            $this->sync->queue($event);

            return $response;
        });
    }

    /**
     * Adds or removes one class. Adding one means the driver can race, so it also answers
     * Available unless they already said Available or Maybe.
     */
    public function chooseClass(int $eventId, int $slotId, Actor $driver, int $classId, bool $wanted, int $pollVersion, ?int $actedAtMs = null): RaceEventResponse
    {
        // Locked first, so two quick taps on different classes both count.
        return RaceEvent::withLock($eventId, function (RaceEvent $event) use ($slotId, $driver, $classId, $wanted, $pollVersion, $actedAtMs) {
            $response = $event->responses()->valid()->with('classes')
                ->where('race_event_slot_id', $slotId)->where('discord_user_id', $driver->discordId)
                ->where('status', '!=', Availability::Unavailable)->first();
            $others = array_values(array_diff($response?->classes->modelKeys() ?? [], [$classId]));

            return $this->record(
                $event->id, $slotId, $driver, $response || ! $wanted ? null : Availability::Available,
                $wanted ? [...$others, $classId] : $others, $pollVersion, $actedAtMs,
            );
        });
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['response' => $message]);
    }
}
