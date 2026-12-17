<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Keeps three different facts apart: what a driver said, what a manager chose, and who actually raced. */
class Participation
{
    public function __construct(private readonly TeamRoster $roster, private readonly RaceEvents $events) {}

    public function recordEligible(int $eventId): void
    {
        $event = RaceEvent::findOrFail($eventId);
        if ($event->eligibility_recorded_at) {
            return;
        }
        $eligible = $this->roster->eligibleFor($event, fresh: true)
            ?? throw new RuntimeException('The team list could not be loaded, so eligible drivers were not recorded.');

        RaceEvent::withLock($eventId, function (RaceEvent $event) use ($eligible) {
            foreach ($eligible as $driver) {
                $event->participants()->updateOrCreate(['discord_user_id' => $driver->discordId], ['discord_name' => mb_substr($driver->name, 0, 120), 'was_eligible' => true]);
            }
            $event->update(['eligibility_recorded_at' => now()]);
        });
    }

    /** @param array<string, bool|null> $attendance by Discord ID; null clears a mistake */
    public function confirmAttendance(RaceEvent $event, array $attendance, Actor $actor): void
    {
        RaceEvent::withLock($event->id, function (RaceEvent $event) use ($attendance, $actor) {
            if ($event->isCancelled() || ! $event->confirmedSlot?->hasStarted()) {
                $this->refuse('Attendance can be recorded once a confirmed race has started.');
            }
            $names = $this->people($event);
            $changes = [];
            foreach ($attendance as $driverId => $attended) {
                $driverId = (string) $driverId;
                $name = $names->get($driverId) ?? $this->refuse('Choose drivers connected to this event.');
                $participant = $event->participants()->firstOrNew(['discord_user_id' => $driverId], ['discord_name' => $name]);
                if ($participant->attended === $attended) {
                    continue;
                }
                $participant->fill([
                    'attended' => $attended,
                    'attendance_by_discord_id' => $actor->discordId,
                    'attendance_by_name' => mb_substr($actor->name, 0, 120),
                    'attendance_at' => now(),
                ])->save();
                $changes[] = $name.': '.self::attendanceLabel($attended);
            }
            if ($changes !== []) {
                $this->events->audit($event, 'attendance_recorded', $actor, ['changes' => $changes]);
            }
        });
    }

    public static function attendanceLabel(?bool $attended): string
    {
        return match ($attended) {
            true => 'Raced',
            false => 'Did not race',
            null => 'Not recorded',
        };
    }

    /** @return Collection<string, string> names by Discord ID, for everyone connected to the event */
    public function people(RaceEvent $event): Collection
    {
        return $event->selections->pluck('discord_name', 'discord_user_id')
            ->union($event->responses->pluck('discord_name', 'discord_user_id'))
            ->union($event->participants->pluck('discord_name', 'discord_user_id'))
            ->sortBy(fn (string $name) => mb_strtolower($name));
    }

    /**
     * Past events matching the filters. Cancelled events are left out because nobody could attend them.
     *
     * @param  array{simulator?: ?string, class?: ?string, from?: ?string, to?: ?string, driver?: ?string}  $filters
     * @return Builder<RaceEvent>
     */
    public function events(array $filters): Builder
    {
        $date = fn (?string $value, string $edge) => filled($value) ? CarbonImmutable::parse($value, config('team_events.default_timezone'))->{$edge}()->utc() : null;
        $from = $date($filters['from'] ?? null, 'startOfDay');
        $to = $date($filters['to'] ?? null, 'endOfDay');
        $driver = $filters['driver'] ?? null;

        return RaceEvent::query()
            ->with(['confirmedSlot', 'slots', 'classes', 'selections.entry.raceClass', 'participants', 'responses' => fn ($responses) => $responses->valid()->with('classes')])
            ->where('status', RaceEventStatus::Closed)
            ->when($filters['simulator'] ?? null, fn ($query, $simulator) => $query->where('simulator', $simulator))
            ->when($filters['class'] ?? null, fn ($query, $class) => $query->whereHas('classes', fn ($classes) => $classes->where('name', $class)))
            ->when($from || $to, fn ($query) => $query->whereHas('slots', fn ($slots) => $slots
                ->where(fn ($slot) => $slot->whereColumn('race_event_slots.id', 'race_events.confirmed_slot_id')->orWhereNull('race_events.confirmed_slot_id'))
                ->when($from, fn ($slot) => $slot->where('starts_at', '>=', $from))
                ->when($to, fn ($slot) => $slot->where('starts_at', '<=', $to))))
            ->when($driver, fn ($query) => $query->where(fn ($any) => $any
                ->whereHas('responses', fn ($responses) => $responses->where('discord_user_id', $driver))
                ->orWhereHas('selections', fn ($selections) => $selections->where('discord_user_id', $driver))
                ->orWhereHas('participants', fn ($participants) => $participants->where('discord_user_id', $driver))))
            ->latest('id');
    }

    /** @return Collection<int, array{id: string, driver: string, availability: string, selection: string, attendance: string}> */
    public function rows(RaceEvent $event, array $filters = []): Collection
    {
        $responses = $event->responses->groupBy('discord_user_id');
        $selections = $event->selections->keyBy('discord_user_id');
        $participants = $event->participants->keyBy('discord_user_id');

        return $this->people($event)
            ->when($filters['driver'] ?? null, fn ($people, $driver) => $people->only([$driver]))
            ->map(function (string $name, string|int $id) use ($event, $responses, $selections, $participants) {
                $selection = $selections->get($id);
                $answers = $responses->get($id, collect());

                return [
                    'id' => (string) $id,
                    'driver' => $name,
                    'availability' => $this->describeAnswers($event, $answers, (bool) $participants->get($id)?->was_eligible),
                    'selection' => $selection?->describe() ?? 'Not selected',
                    'attendance' => self::attendanceLabel($participants->get($id)?->attended),
                    'classes' => $answers->flatMap->classes->pluck('name')->push($selection?->entry?->raceClass->name)->filter()->unique()->values()->all(),
                ];
            })
            ->when($filters['class'] ?? null, fn ($rows, $class) => $rows->filter(fn (array $row) => in_array($class, $row['classes'], true)))
            ->values();
    }

    /** Deletes events, and everything recorded about them, once they are older than the configured limit. */
    public function prune(): int
    {
        $days = (int) config('team_events.retention_days');
        if ($days < 1) {
            return 0;
        }

        return RaceEvent::where('created_at', '<', now()->subDays($days))
            ->whereDoesntHave('slots', fn ($slots) => $slots->where('starts_at', '>=', now()->subDays($days)))
            ->get()->each->delete()->count();
    }

    /** @param Collection<int, RaceEventResponse> $answers */
    private function describeAnswers(RaceEvent $event, Collection $answers, bool $wasEligible): string
    {
        if ($event->confirmed_slot_id && $answer = $answers->firstWhere('race_event_slot_id', $event->confirmed_slot_id)) {
            return $answer->status->label();
        }
        if ($answers->isNotEmpty()) {
            $counts = collect(Availability::cases())->map(fn (Availability $status) => [$answers->where('status', $status)->count(), $status])
                ->filter(fn (array $pair) => $pair[0] > 0)->map(fn (array $pair) => "{$pair[0]} ".mb_strtolower($pair[1]->label()))->implode(', ');

            return $event->confirmed_slot_id ? "No answer for the confirmed date ({$counts} on others)" : ucfirst($counts);
        }

        return $wasEligible ? 'No answer' : 'Not known';
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['attendance' => $message]);
    }
}
