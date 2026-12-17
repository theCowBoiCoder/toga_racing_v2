<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\PollPublisher;
use Throwable;

class PublishRaceEvent extends TeamEventJob
{
    // Only rate limiting is retried. Every other failure is recorded for a manager to decide on.
    public int $tries = 10;

    public function __construct(public int $eventId)
    {
        $this->useTeamQueue();
    }

    public function handle(PollPublisher $publisher): void
    {
        try {
            $publisher->send($this->eventId);
        } catch (DiscordApiException $exception) {
            $this->release($exception->retryAfter ?? 5);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(PollPublisher::class)->abandon($this->eventId, 'Publishing stopped unexpectedly.');
    }
}
