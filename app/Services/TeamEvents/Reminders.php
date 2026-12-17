<?php

namespace App\Services\TeamEvents;

use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/** Asks eligible drivers who have not finished answering, one at a time and never the whole team. */
class Reminders
{
    private const MANUAL_COOLDOWN_MINUTES = 60;

    /** A poll published shortly before its deadline gets this long before anyone is reminded. */
    private const SETTLING_MINUTES = 60;

    public function __construct(
        private readonly TeamRoster $roster,
        private readonly Notices $notices,
        private readonly RaceEvents $events,
    ) {}

    /** @return int how many drivers are being reminded */
    public function sendNow(RaceEvent $event, Actor $actor): int
    {
        if (! config('team_events.publishing_enabled')) {
            $this->refuse('Sending to Discord is switched off.');
        }
        if (! $event->acceptsResponses()) {
            $this->refuse('This poll is closed, so there is nothing to remind drivers about.');
        }
        $sent = $this->remind($event, 'manual-'.now()->getTimestamp(), now()->subMinutes(self::MANUAL_COOLDOWN_MINUTES), $actor);

        return $sent ?? $this->refuse('The team list could not be loaded from Discord, so nobody was reminded. Try again shortly.');
    }

    /** Reminds once per event as its deadline approaches. Safe to run as often as you like. */
    public function sendDue(): int
    {
        $hours = (int) config('team_events.reminder_hours');
        if ($hours < 1 || ! config('team_events.publishing_enabled')) {
            return 0;
        }

        return RaceEvent::where('status', RaceEventStatus::Open)
            ->where('response_deadline_at', '>', now())
            ->where('response_deadline_at', '<=', now()->addHours($hours))
            ->where('opened_at', '<=', now()->subMinutes(self::SETTLING_MINUTES))
            ->get()
            ->sum(function (RaceEvent $event) use ($hours) {
                // Anyone a manager has already chased in this window is left alone.
                $sent = $this->remind($event, 'deadline', $event->response_deadline_at->subHours($hours), Actor::system());
                if ($sent === null) {
                    Log::warning('Deadline reminders are waiting for the team list.', ['event_id' => $event->id]);
                }

                return $sent ?? 0;
            });
    }

    /** @return int|null null when the roster is unknown */
    private function remind(RaceEvent $event, string $occasion, CarbonInterface $notRemindedSince, Actor $actor): ?int
    {
        $eligible = $this->roster->eligibleFor($event, fresh: true);
        if ($eligible === null) {
            return null;
        }

        return RaceEvent::withLock($event->id, function (RaceEvent $event) use ($eligible, $occasion, $notRemindedSince, $actor) {
            if (! $event->acceptsResponses()) {
                return 0;
            }
            $recent = $event->notices()->where('kind', 'reminder')->where('created_at', '>', $notRemindedSince)->pluck('discord_user_id')->all();
            $deadline = $event->response_deadline_at ? " Please respond <t:{$event->response_deadline_at->getTimestamp()}:R>." : '';

            $sent = $eligible->except($recent)
                ->filter(fn (TeamMember $driver) => $event->isWaitingFor($driver->discordId))
                ->filter(fn (TeamMember $driver) => $this->notices->queue($event, 'reminder', $occasion, $driver->discordId,
                    'Can you race **'.PollMessage::text($event->name, 180)."**? You still have a date to answer.{$deadline}"))
                ->count();
            if ($sent > 0) {
                $this->events->audit($event, 'reminded', $actor, ['drivers' => $sent]);
            }

            return $sent;
        });
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['event' => $message]);
    }
}
