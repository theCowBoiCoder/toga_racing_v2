<?php

namespace App\Services\TeamEvents;

use App\Jobs\SyncRaceEventMessage;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;

/** Keeps the published Discord message matching the event. */
class PollSync
{
    public function __construct(private readonly DiscordApi $discord, private readonly PollMessage $message) {}

    /** Call inside the transaction that changed the event or its responses. */
    public function queue(RaceEvent $event): void
    {
        if ($event->discord_message_id === null) {
            return;
        }
        $event->increment('content_version', 1, ['sync_error' => null]);
        SyncRaceEventMessage::dispatch($event->id);
    }

    /** Picks up messages left behind, for instance after a worker was restarted. Permanent failures wait for a manager. */
    public function queueOverdue(): int
    {
        return RaceEvent::whereNotNull('discord_message_id')->whereNull('sync_error')
            ->whereColumn('synced_version', '<', 'content_version')
            ->where('updated_at', '<', now()->subMinutes(5))
            ->pluck('id')->each(fn (int $id) => SyncRaceEventMessage::dispatch($id))->count();
    }

    /** @throws DiscordApiException when the edit is worth trying again */
    public function push(int $eventId): void
    {
        $event = RaceEvent::find($eventId);
        if (! $event?->discord_message_id || ! config('team_events.publishing_enabled')) {
            return;
        }
        $version = $event->content_version;

        try {
            $this->discord->request('patch', "channels/{$event->discord_channel_id}/messages/{$event->discord_message_id}", [
                'embeds' => [$this->message->embed($event, AvailabilitySummary::for($event))],
                'components' => $this->message->components($event),
            ]);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null || $exception->outcomeUnknown) {
                throw $exception;
            }
            // For example the message or channel was deleted. Trying again would not help.
            $this->recordFailure($eventId, $exception->getMessage());

            return;
        }

        RaceEvent::whereKey($eventId)->update(['synced_version' => $version, 'sync_error' => null]);
        if (RaceEvent::whereKey($eventId)->value('content_version') !== $version) {
            SyncRaceEventMessage::dispatch($eventId);
        }
    }

    public function recordFailure(int $eventId, string $error): void
    {
        RaceEvent::whereKey($eventId)->update(['sync_error' => mb_substr($error, 0, 500)]);
    }
}
