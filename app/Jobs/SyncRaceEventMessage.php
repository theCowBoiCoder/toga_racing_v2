<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\PollSync;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** Many quick votes share one queued job, which always sends the state at the time it runs. */
class SyncRaceEventMessage extends TeamEventJob implements ShouldBeUniqueUntilProcessing
{
    public int $maxExceptions = 4;

    public int $uniqueFor = 120;

    public function __construct(public int $eventId)
    {
        $this->useTeamQueue();
        $this->delay(2);
    }

    public function uniqueId(): string
    {
        return (string) $this->eventId;
    }

    /** Edits to one message never overlap, so an older one cannot land last. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->eventId))->releaseAfter(3)->expireAfter(60)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(PollSync $sync): void
    {
        try {
            $sync->push($this->eventId);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter === null) {
                throw $exception;
            }
            $this->release($exception->retryAfter);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(PollSync::class)->recordFailure($this->eventId, $exception?->getMessage() ?? 'The update did not finish.');
    }
}
