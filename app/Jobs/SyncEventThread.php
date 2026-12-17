<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\EventThreads;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class SyncEventThread extends TeamEventJob implements ShouldBeUniqueUntilProcessing
{
    public int $maxExceptions = 4;

    public int $uniqueFor = 120;

    public function __construct(public int $eventId)
    {
        $this->useTeamQueue();
    }

    public function uniqueId(): string
    {
        return (string) $this->eventId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->eventId))->releaseAfter(5)->expireAfter(60)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(EventThreads $threads): void
    {
        try {
            $threads->sync($this->eventId);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter === null) {
                throw $exception;
            }
            $this->release($exception->retryAfter);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(EventThreads::class)->recordFailure($this->eventId, $exception?->getMessage() ?? 'The update did not finish.');
    }
}
