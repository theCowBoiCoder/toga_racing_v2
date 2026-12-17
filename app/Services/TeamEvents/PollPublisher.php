<?php

namespace App\Services\TeamEvents;

use App\Enums\PublishState;
use App\Enums\RaceEventStatus;
use App\Jobs\PublishRaceEvent;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Posts a draft to Discord at most once and opens its poll. If Discord's answer is
 * lost, the event waits as "uncertain" until a manager says what actually happened.
 */
class PollPublisher
{
    public function __construct(
        private readonly DiscordApi $discord,
        private readonly PollMessage $message,
        private readonly RaceEvents $events,
    ) {}

    public function request(RaceEvent $event, Actor $actor): void
    {
        if (! config('team_events.publishing_enabled')) {
            $this->refuse('Publishing to Discord is switched off.');
        }

        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($actor) {
            if ($event->publish_state?->isInFlight()) {
                $this->refuse('This event is already being published.');
            }
            $this->events->assertCanOpen($event);
            $event->update(['publish_state' => PublishState::Queued, 'publish_error' => null]);
            $this->events->audit($event, 'publish_requested', $actor);
            PublishRaceEvent::dispatch($event->id);
        });
    }

    /** @throws DiscordApiException only when rate limited, in which case nothing was posted */
    public function send(int $eventId): void
    {
        $event = $this->claim($eventId);
        if (! $event) {
            return;
        }

        try {
            $posted = $this->discord->request('post', "channels/{$event->discord_channel_id}/messages", $this->message->toPublish($event));
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null) {
                $event->update(['publish_state' => PublishState::Queued]);

                throw $exception;
            }
            Log::warning('Race event could not be published.', ['event_id' => $eventId, 'error' => $exception->getMessage()]);
            $this->stop($event, $exception->outcomeUnknown ? PublishState::Uncertain : PublishState::Failed, $exception->getMessage());

            return;
        }

        $this->markPublished($eventId, (string) $posted['id']);
    }

    /** A manager found the message in Discord. Checks it really is this event's poll before linking it. */
    public function confirmPosted(RaceEvent $event, string $messageIdOrLink, Actor $actor): void
    {
        $this->assertUncertain($event);
        if (! preg_match('/(\d{15,22})\/?$/', trim($messageIdOrLink), $matches)) {
            $this->refuse('Paste the message link or message ID from Discord.');
        }

        try {
            $found = $this->discord->request('get', "channels/{$event->discord_channel_id}/messages/{$matches[1]}");
        } catch (DiscordApiException $exception) {
            $this->refuse('That message could not be read from Discord. '.$exception->getMessage());
        }
        if ((string) data_get($found, 'author.id') !== (string) config('services.discord.client_id')
            || data_get($found, 'embeds.0.footer.text') !== PollMessage::footer($event)) {
            $this->refuse('That message is not the poll for this event.');
        }

        $this->events->audit($event, 'message_linked', $actor);
        $this->markPublished($event->id, $matches[1]);
    }

    /** A manager checked the channel and the message is not there, so the draft can be published again. */
    public function confirmNotPosted(RaceEvent $event, Actor $actor): void
    {
        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($actor) {
            $this->assertUncertain($event);
            $this->events->audit($event, 'confirmed_not_posted', $actor);
            $this->stop($event, PublishState::Failed, 'A manager confirmed the message was not posted.');
        });
    }

    /** The job died. If it had started sending, we cannot know whether the message was posted. */
    public function abandon(int $eventId, string $reason): void
    {
        RaceEvent::withLock($eventId, function (RaceEvent $event) use ($reason) {
            match ($event->publish_state) {
                PublishState::Queued => $this->stop($event, PublishState::Failed, $reason),
                PublishState::Sending => $this->stop($event, PublishState::Uncertain, $reason),
                default => null,
            };
        });
    }

    private function claim(int $eventId): ?RaceEvent
    {
        return RaceEvent::withLock($eventId, function (RaceEvent $event) {
            if ($event->publish_state === PublishState::Sending) {
                // A previous attempt was interrupted after it started sending.
                $this->stop($event, PublishState::Uncertain, 'Publishing was interrupted.');

                return null;
            }
            if ($event->publish_state !== PublishState::Queued) {
                return null;
            }

            try {
                if (! config('team_events.publishing_enabled')) {
                    $this->refuse('Publishing to Discord is switched off.');
                }
                $this->events->assertCanOpen($event);
            } catch (ValidationException $exception) {
                $this->stop($event, PublishState::Failed, $exception->getMessage());

                return null;
            }

            $event->update(['publish_state' => PublishState::Sending]);

            return $event;
        });
    }

    private function markPublished(int $eventId, string $messageId): void
    {
        RaceEvent::withLock($eventId, fn (RaceEvent $event) => $event->update([
            'status' => RaceEventStatus::Open,
            'opened_at' => now(),
            'publish_state' => PublishState::Published,
            'publish_error' => null,
            'discord_guild_id' => config('team_events.guild_id'),
            'discord_message_id' => $messageId,
        ]));
    }

    private function stop(RaceEvent $event, PublishState $state, string $error): void
    {
        $event->update(['publish_state' => $state, 'publish_error' => mb_substr($error, 0, 500)]);
    }

    private function assertUncertain(RaceEvent $event): void
    {
        if ($event->publish_state !== PublishState::Uncertain) {
            $this->refuse('This event is not waiting for a publishing check.');
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['event' => $message]);
    }
}
