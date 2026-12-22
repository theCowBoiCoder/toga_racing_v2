<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\TeamChannels;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class SyncTeamChannel extends TeamEventJob implements ShouldBeUniqueUntilProcessing
{
    public int $maxExceptions = 4;

    public int $uniqueFor = 120;

    public function __construct(public int $entryId)
    {
        $this->useTeamQueue();
    }

    public function uniqueId(): string
    {
        return (string) $this->entryId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->entryId))->releaseAfter(5)->expireAfter(60)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(TeamChannels $channels): void
    {
        try {
            $channels->sync($this->entryId);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter === null) {
                throw $exception;
            }
            $this->release($exception->retryAfter);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(TeamChannels::class)->recordFailure($this->entryId, $exception?->getMessage() ?? 'The update did not finish.');
    }
}
