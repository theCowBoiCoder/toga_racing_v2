<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\CommandRegistration;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/** Sends the settings as they are when it runs, so several quick changes need only one. */
class UpdateRaceEventCommand extends TeamEventJob implements ShouldBeUniqueUntilProcessing
{
    public int $maxExceptions = 4;

    public int $uniqueFor = 120;

    public function __construct()
    {
        $this->useTeamQueue();
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping)->releaseAfter(5)->expireAfter(60)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(CommandRegistration $command): void
    {
        try {
            $command->register();
        } catch (DiscordApiException $exception) {
            if ($exception->retryAfter !== null) {
                $this->release($exception->retryAfter);
            } elseif ($exception->outcomeUnknown) {
                throw $exception;
            } else {
                // Trying again would not help. The simulators page keeps saying that it is out of date.
                Log::error('The /race-event command could not be updated.', ['error' => $exception->getMessage()]);
            }
        }
    }
}
