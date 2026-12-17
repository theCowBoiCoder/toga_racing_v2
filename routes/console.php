<?php

use App\Services\TeamEvents\EventThreads;
use App\Services\TeamEvents\Participation;
use App\Services\TeamEvents\PollSync;
use App\Services\TeamEvents\RaceEvents;
use App\Services\TeamEvents\Reminders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('race-events:close-expired', function (RaceEvents $events) {
    $this->info("Closed {$events->closeExpired()} polls.");
})->purpose('Close race event polls whose deadline or last date has passed');

Artisan::command('race-events:sync-messages', function (PollSync $sync) {
    $this->info("Queued {$sync->queueOverdue()} message updates.");
})->purpose('Update Discord poll messages that have fallen behind');

Artisan::command('race-events:send-reminders', function (Reminders $reminders) {
    $this->info("Queued {$reminders->sendDue()} reminders.");
})->purpose('Remind drivers who have not answered polls that close soon');

Artisan::command('race-events:archive-threads', function (EventThreads $threads) {
    $this->info("Queued {$threads->archiveFinished()} threads to archive.");
})->purpose('Archive discussion threads for finished events');

Artisan::command('race-events:prune-history', function (Participation $participation) {
    $this->info("Deleted {$participation->prune()} events.");
})->purpose('Permanently delete events older than TEAM_EVENTS_RETENTION_DAYS');

Artisan::command('race-events:prune-receipts', function () {
    DB::table('discord_interaction_receipts')->where('received_at', '<', now()->subDay())->delete();
})->purpose('Forget Discord interactions too old to be replayed');

Schedule::when(fn () => (bool) config('team_events.enabled'))->group(function () {
    Schedule::command('race-events:close-expired')->everyMinute()->withoutOverlapping(10);
    Schedule::command('race-events:sync-messages')->everyFiveMinutes()->withoutOverlapping(10);
    Schedule::command('race-events:send-reminders')->everyFiveMinutes()->withoutOverlapping(10);
    Schedule::command('race-events:archive-threads')->hourly()->withoutOverlapping(10);
    Schedule::command('race-events:prune-history')->daily();
    Schedule::command('race-events:prune-receipts')->daily();
});
