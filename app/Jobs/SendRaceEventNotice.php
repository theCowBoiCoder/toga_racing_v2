<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\Notices;
use DateTimeInterface;
use Throwable;

class SendRaceEventNotice extends TeamEventJob
{
    public int $maxExceptions = 3;

    public function __construct(public int $noticeId)
    {
        $this->useTeamQueue();
    }

    /** Short enough that Discord still recognises a repeated nonce. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function backoff(): array
    {
        return [3, 10];
    }

    public function handle(Notices $notices): void
    {
        try {
            $notices->deliver($this->noticeId);
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter === null) {
                throw $exception;
            }
            $this->release($exception->retryAfter);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(Notices::class)->recordFailure($this->noticeId, $exception?->getMessage() ?? 'Delivery did not finish.');
    }
}
