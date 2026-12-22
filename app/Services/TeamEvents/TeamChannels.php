<?php

namespace App\Services\TeamEvents;

use App\Jobs\SyncTeamChannel;
use App\Models\RaceEvent;
use App\Models\RaceEventEntry;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An optional private text channel for one car's drivers, beside its simulator's own channel.
 * Only ever touches channels it created, and never deletes one: the conversation is the team's.
 */
class TeamChannels
{
    private const TEXT_CHANNEL = 0;

    private const ROLE = 0;

    private const MEMBER = 1;

    private const VIEW = 1 << 10;

    /** View the channel, send messages and read what was said before. */
    private const TAKE_PART = self::VIEW | 1 << 11 | 1 << 16;

    public function __construct(
        private readonly DiscordApi $discord,
        private readonly TeamRoster $roster,
        private readonly RaceEvents $events,
        private readonly SimulatorSettings $simulators,
    ) {}

    public static function isEnabled(): bool
    {
        return config('team_events.publishing_enabled') && config('team_events.team_channels_enabled');
    }

    public function request(RaceEvent $event, int $entryId, Actor $actor): void
    {
        if (! self::isEnabled()) {
            $this->refuse('Team channels are switched off.');
        }

        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($entryId, $actor) {
            if ($this->isOver($event)) {
                $this->refuse('A team channel needs a confirmed race that has not started.');
            }
            $entry = $event->entries()->findOrFail($entryId);
            if (! $entry->channel_requested_at) {
                $this->events->audit($event, 'team_channel_requested', $actor, ['car' => $entry->title()]);
            }
            $entry->update(['channel_requested_at' => $entry->channel_requested_at ?? now(), 'channel_error' => null]);
            SyncTeamChannel::dispatch($entry->id);
        });
    }

    /** Call inside the transaction that changed the line-up. Does nothing for teams without a channel. */
    public static function queue(RaceEvent $event): void
    {
        $event->entries()->whereNotNull('channel_requested_at')->pluck('id')->each(fn (int $id) => SyncTeamChannel::dispatch($id));
    }

    /** @throws DiscordApiException when trying again may help */
    public function sync(int $entryId): void
    {
        $entry = RaceEventEntry::with('event.confirmedSlot')->find($entryId);
        if (! $entry?->channel_requested_at || ! self::isEnabled() || $this->isOver($entry->event)) {
            return;
        }

        try {
            $channelId = $entry->channel_id ?? $this->find($entry) ?? $this->create($entry);
            RaceEventEntry::whereKey($entryId)->update(['channel_id' => $channelId]);
            $this->syncMembers($entry, $channelId);
            RaceEventEntry::whereKey($entryId)->update(['channel_error' => null]);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null || $exception->outcomeUnknown) {
                throw $exception;
            }
            $this->recordFailure($entryId, $exception->getMessage());
        }
    }

    public function recordFailure(int $entryId, string $error): void
    {
        RaceEventEntry::whereKey($entryId)->update(['channel_error' => mb_substr($error, 0, 500)]);
    }

    /** Looks for a channel left by an attempt whose reply was lost, so trying again never makes a second one. */
    private function find(RaceEventEntry $entry): ?string
    {
        $channel = collect($this->discord->request('get', 'guilds/'.config('team_events.guild_id').'/channels'))
            ->first(fn (array $channel) => (int) ($channel['type'] ?? -1) === self::TEXT_CHANNEL
                && str_ends_with((string) ($channel['topic'] ?? ''), $this->reference($entry)));

        return $channel ? (string) $channel['id'] : null;
    }

    private function create(RaceEventEntry $entry): string
    {
        $event = $entry->event;
        $beside = $this->simulators->routing($event->simulator)['discord_channel_id'] ?? $event->discord_channel_id;
        $category = $beside ? ($this->discord->request('get', "channels/{$beside}")['parent_id'] ?? null) : null;

        return (string) $this->discord->request('post', 'guilds/'.config('team_events.guild_id').'/channels', [
            'name' => mb_substr(Str::slug("{$entry->number} {$entry->name} {$event->name}") ?: "team-{$entry->id}", 0, 90),
            'type' => self::TEXT_CHANNEL,
            'topic' => mb_substr("{$event->name} · {$entry->label()}", 0, 800).$this->reference($entry),
            'parent_id' => $category,
            // Private from the moment it exists: drivers are let in one by one afterwards.
            'permission_overwrites' => [
                // "@everyone" shares the server's ID.
                ['id' => config('team_events.guild_id'), 'type' => self::ROLE, 'deny' => (string) self::VIEW],
                ['id' => (string) config('services.discord.client_id'), 'type' => self::MEMBER, 'allow' => (string) self::TAKE_PART],
                ...array_map(fn (array $role) => ['id' => $role['id'], 'type' => self::ROLE, 'allow' => (string) self::TAKE_PART], config('team_events.manager_roles')),
            ],
        ])['id'];
    }

    /** People a manager added to the channel by hand are left alone, unless they are in this event's line-up. */
    private function syncMembers(RaceEventEntry $entry, string $channelId): void
    {
        $roster = $this->roster->eligibleFor($entry->event, fresh: true);
        if ($roster === null) {
            throw new DiscordApiException('The team list could not be loaded, so channel members were not changed.', 0, outcomeUnknown: true);
        }

        try {
            $channel = $this->discord->request('get', "channels/{$channelId}");
        } catch (DiscordApiException $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
            // Deleted in Discord. Wait to be asked again instead of bringing it back uninvited.
            RaceEventEntry::whereKey($entry->id)->update(['channel_id' => null, 'channel_requested_at' => null]);
            throw new DiscordApiException('The channel no longer exists in Discord.', 404, previous: $exception);
        }

        $inside = collect($channel['permission_overwrites'] ?? [])->where('type', self::MEMBER)->map(fn (array $member) => (string) $member['id']);
        foreach ($entry->event->selections()->get() as $selection) {
            $id = $selection->discord_user_id;
            $belongs = $selection->isActive() && $selection->race_event_entry_id === $entry->id && $roster->has($id);
            if ($belongs && ! $inside->contains($id)) {
                $this->discord->request('put', "channels/{$channelId}/permissions/{$id}", ['type' => self::MEMBER, 'allow' => (string) self::TAKE_PART]);
            } elseif (! $belongs && $inside->contains($id)) {
                $this->discord->request('delete', "channels/{$channelId}/permissions/{$id}");
            }
        }
    }

    private function isOver(RaceEvent $event): bool
    {
        return $event->isCancelled() || ! $event->confirmedSlot || $event->confirmedSlot->hasStarted();
    }

    private function reference(RaceEventEntry $entry): string
    {
        return " · ref {$entry->id}-{$entry->created_at->getTimestamp()}";
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['line_up' => $message]);
    }
}
