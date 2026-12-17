<?php

namespace App\Services\TeamEvents;

use App\Jobs\SyncEventThread;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Validation\ValidationException;

/**
 * An optional private Discord thread for the people in a confirmed line-up. Only ever
 * touches the thread it created: no other channels, and no roles.
 */
class EventThreads
{
    private const PRIVATE_THREAD = 12;

    private const ARCHIVE_AFTER_HOURS = 24;

    public function __construct(
        private readonly DiscordApi $discord,
        private readonly TeamRoster $roster,
        private readonly RaceEvents $events,
    ) {}

    public static function isEnabled(): bool
    {
        return config('team_events.publishing_enabled') && config('team_events.threads_enabled');
    }

    public function request(RaceEvent $event, Actor $actor): void
    {
        if (! self::isEnabled()) {
            $this->refuse('Discussion threads are switched off.');
        }

        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($actor) {
            if ($event->isCancelled() || ! $event->confirmedSlot) {
                $this->refuse('A discussion thread needs a confirmed event.');
            }
            if ($event->thread_archived_at) {
                $this->refuse('This event’s thread has been archived.');
            }
            if (! $event->thread_requested_at) {
                $this->events->audit($event, 'thread_requested', $actor);
            }
            $event->update([
                'thread_requested_at' => $event->thread_requested_at ?? now(),
                'thread_channel_id' => $event->thread_channel_id ?? (config('team_events.thread_channel') ?: $event->discord_channel_id),
                'thread_error' => null,
            ]);
            SyncEventThread::dispatch($event->id);
        });
    }

    /** Call inside the transaction that changed the line-up or the event. Does nothing for events without a thread. */
    public static function queue(RaceEvent $event): void
    {
        if ($event->thread_requested_at && ! $event->thread_archived_at) {
            SyncEventThread::dispatch($event->id);
        }
    }

    /** Archives threads a day after the race should have finished. */
    public function archiveFinished(): int
    {
        return RaceEvent::with('confirmedSlot')->whereNotNull('thread_id')->whereNull('thread_archived_at')->get()
            ->filter(fn (RaceEvent $event) => $this->hasFinished($event))
            ->each(fn (RaceEvent $event) => SyncEventThread::dispatch($event->id))->count();
    }

    /** @throws DiscordApiException when trying again may help */
    public function sync(int $eventId): void
    {
        $event = RaceEvent::with('confirmedSlot')->find($eventId);
        if (! $event?->thread_requested_at || $event->thread_archived_at || ! self::isEnabled()) {
            return;
        }
        $ending = $event->isCancelled() || $this->hasFinished($event);

        try {
            $threadId = $event->thread_id ?? $this->find($event) ?? ($ending ? null : $this->create($event));
            if ($threadId !== null) {
                RaceEvent::whereKey($eventId)->update(['thread_id' => $threadId]);
                $ending ? $this->archive($event, $threadId) : $this->syncMembers($event, $threadId);
            }
            RaceEvent::whereKey($eventId)->update(['thread_error' => null] + ($ending ? ['thread_archived_at' => now()] : []));
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null || $exception->outcomeUnknown) {
                throw $exception;
            }
            $this->recordFailure($eventId, $exception->getMessage());
        }
    }

    public function recordFailure(int $eventId, string $error): void
    {
        RaceEvent::whereKey($eventId)->update(['thread_error' => mb_substr($error, 0, 500)]);
    }

    /** Looks for a thread left by an attempt whose reply was lost, so trying again never makes a second one. */
    private function find(RaceEvent $event): ?string
    {
        $active = $this->discord->request('get', 'guilds/'.config('team_events.guild_id').'/threads/active');
        $thread = collect($active['threads'] ?? [])->first(fn (array $thread) => (int) ($thread['type'] ?? 0) === self::PRIVATE_THREAD
            && (string) ($thread['owner_id'] ?? '') === (string) config('services.discord.client_id')
            && (string) ($thread['parent_id'] ?? '') === $event->thread_channel_id
            && str_ends_with((string) ($thread['name'] ?? ''), $this->suffix($event)));

        return $thread ? (string) $thread['id'] : null;
    }

    private function create(RaceEvent $event): string
    {
        return (string) $this->discord->request('post', "channels/{$event->thread_channel_id}/threads", [
            'name' => $this->name($event),
            'type' => self::PRIVATE_THREAD,
            // Members cannot bring in people who are not in the line-up.
            'invitable' => false,
            'auto_archive_duration' => 10080,
        ])['id'];
    }

    /** Adding someone to a thread is also how Discord tells them about it. */
    private function syncMembers(RaceEvent $event, string $threadId): void
    {
        $roster = $this->roster->eligibleFor($event, fresh: true);
        if ($roster === null) {
            throw new DiscordApiException('The team list could not be loaded, so thread members were not changed.', 0, outcomeUnknown: true);
        }

        foreach ($event->selections()->get() as $selection) {
            $belongs = $selection->isActive() && $roster->has($selection->discord_user_id);
            try {
                $this->discord->request($belongs ? 'put' : 'delete', "channels/{$threadId}/thread-members/{$selection->discord_user_id}");
            } catch (DiscordApiException $exception) {
                // Already gone from the thread or the server.
                if ($belongs || $exception->status !== 404) {
                    throw $exception;
                }
            }
        }
    }

    private function archive(RaceEvent $event, string $threadId): void
    {
        try {
            $this->discord->request('patch', "channels/{$threadId}", [
                'name' => $this->name($event, $event->isCancelled() ? 'Cancelled: ' : ''),
                'archived' => true,
                'locked' => true,
            ]);
        } catch (DiscordApiException $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
        }
    }

    private function hasFinished(RaceEvent $event): bool
    {
        return $event->confirmedSlot !== null && now()->greaterThanOrEqualTo(
            $event->confirmedSlot->starts_at->addMinutes($event->duration_minutes ?? 0)->addHours(self::ARCHIVE_AFTER_HOURS)
        );
    }

    private function name(RaceEvent $event, string $prefix = ''): string
    {
        return mb_substr($prefix.$event->name, 0, 80).$this->suffix($event);
    }

    private function suffix(RaceEvent $event): string
    {
        return " · #{$event->id}";
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['line_up' => $message]);
    }
}
