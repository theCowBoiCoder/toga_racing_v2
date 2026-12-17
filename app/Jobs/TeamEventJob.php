<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Shared queue settings for Discord work: its own queue, dispatched only once the database change is committed. */
abstract class TeamEventJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    protected function useTeamQueue(): void
    {
        $this->onConnection(config('team_events.queue_connection'))->onQueue('discord')->afterCommit();
    }
}
