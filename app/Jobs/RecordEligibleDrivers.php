<?php

namespace App\Jobs;

use App\Services\TeamEvents\Participation;

/** Runs when a poll closes, while the team list still matches who could have answered. */
class RecordEligibleDrivers extends TeamEventJob
{
    public int $tries = 5;

    public function __construct(public int $eventId)
    {
        $this->useTeamQueue();
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(Participation $participation): void
    {
        $participation->recordEligible($this->eventId);
    }
}
