<?php

namespace App\Services\TeamEvents;

use App\Jobs\SendRaceEventNotice;
use App\Models\RaceEvent;
use App\Models\RaceEventNotice;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Support\Facades\Log;

/** Sends one driver one message about an event: directly, or by a single mention in the event channel where allowed. */
class Notices
{
    public function __construct(private readonly DiscordApi $discord) {}

    /**
     * @param  string  $occasion  identifies the reason; the same driver is told once per occasion
     * @return bool false when this driver has already been told
     */
    public function queue(RaceEvent $event, string $kind, string $occasion, string $discordUserId, string $text, bool $mayUseChannel = true): bool
    {
        $notice = RaceEventNotice::firstOrCreate(
            ['dedupe_key' => "{$kind}:{$event->id}:{$occasion}:{$discordUserId}"],
            [
                'race_event_id' => $event->id,
                'kind' => $kind,
                'discord_user_id' => $discordUserId,
                'body' => $text."\n".route('team.events.show', $event),
                'may_use_channel' => $mayUseChannel,
            ],
        );
        if ($notice->wasRecentlyCreated) {
            SendRaceEventNotice::dispatch($notice->id);
        }

        return $notice->wasRecentlyCreated;
    }

    /** @throws DiscordApiException when delivery is worth trying again */
    public function deliver(int $noticeId): void
    {
        $notice = RaceEventNotice::with('event')->find($noticeId);
        if (! $notice || $notice->state !== 'pending') {
            return;
        }
        if (! config('team_events.publishing_enabled')) {
            $this->recordFailure($noticeId, 'Sending to Discord is switched off.');

            return;
        }
        if (! $this->isStillRelevant($notice)) {
            $notice->update(['state' => 'skipped']);

            return;
        }

        try {
            $channel = $this->discord->request('post', 'users/@me/channels', ['recipient_id' => $notice->discord_user_id]);
            $this->send($notice, (string) $channel['id'], $notice->body, []);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null || $exception->outcomeUnknown) {
                throw $exception;
            }
            if (! $notice->may_use_channel) {
                $this->recordFailure($noticeId, $exception->getMessage());

                return;
            }
            $this->deliverToChannel($notice);
        }
    }

    public function recordFailure(int $noticeId, string $error): void
    {
        Log::warning('A race event notice was not delivered.', ['notice_id' => $noticeId, 'error' => $error]);
        RaceEventNotice::whereKey($noticeId)->where('state', 'pending')->update(['state' => 'failed', 'error' => mb_substr($error, 0, 500)]);
    }

    private function deliverToChannel(RaceEventNotice $notice): void
    {
        try {
            $this->send($notice, $notice->event->discord_channel_id, "<@{$notice->discord_user_id}> {$notice->body}", [$notice->discord_user_id]);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null || $exception->outcomeUnknown) {
                throw $exception;
            }
            $this->recordFailure($notice->id, $exception->getMessage());
        }
    }

    /** @param list<string> $mentions */
    private function send(RaceEventNotice $notice, string $channelId, string $content, array $mentions): void
    {
        $this->discord->request('post', "channels/{$channelId}/messages", [
            'content' => $content,
            'allowed_mentions' => ['parse' => [], 'users' => $mentions],
            'nonce' => "race-notice-{$notice->id}",
            'enforce_nonce' => true,
        ]);
        $notice->update(['state' => 'sent', 'sent_at' => now()]);
    }

    /** Things may have moved on while the notice was queued. */
    private function isStillRelevant(RaceEventNotice $notice): bool
    {
        return match ($notice->kind) {
            'changed' => $notice->event->acceptsResponses(),
            'reminder' => $notice->event->acceptsResponses() && $notice->event->isWaitingFor($notice->discord_user_id),
            // Only a driver's latest place is worth sending.
            'selection' => ! $notice->event->isCancelled() && $notice->event->notices()->where('kind', 'selection')
                ->where('discord_user_id', $notice->discord_user_id)->where('id', '>', $notice->id)->doesntExist(),
            default => true,
        };
    }
}
