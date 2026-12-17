<?php

namespace App\Http\Controllers;

use App\Models\RaceEvent;
use App\Models\RaceEventClass;
use App\Models\RaceEventParticipant;
use App\Models\RaceEventResponse;
use App\Models\RaceEventSelection;
use App\Services\TeamEvents\Participation;
use App\Services\TeamEvents\SimulatorSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Manager-only. Access is enforced by the `team:manager` middleware. */
class ParticipationController extends Controller
{
    public function __construct(private readonly Participation $participation, private readonly SimulatorSettings $simulators) {}

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $events = $this->participation->events($filters)->paginate(15)->withQueryString();

        return view('team.manage.participation', [
            'filters' => $filters,
            'simulators' => $this->simulators->all()->pluck('name'),
            'events' => $events,
            'rows' => $events->getCollection()->mapWithKeys(fn (RaceEvent $event) => [$event->id => $this->participation->rows($event, $filters)]),
            'classes' => RaceEventClass::withTrashed()->distinct()->orderBy('name')->pluck('name'),
            'drivers' => collect([RaceEventResponse::class, RaceEventSelection::class, RaceEventParticipant::class])
                ->reduce(fn ($names, string $model) => $names->union($model::query()->latest('id')->pluck('discord_name', 'discord_user_id')), collect())->sort(),
        ]);
    }

    /** Names and outcomes only: no Discord IDs, reasons or messages. */
    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $member = $request->attributes->get('team_member');
        Log::info('Team participation exported.', ['by_discord_id' => $member->discordId, 'filters' => array_filter($filters)]);

        return response()->streamDownload(function () use ($filters) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\u{FEFF}");
            fputcsv($file, ['Event', 'Date', 'Simulator', 'Driver', 'Availability', 'Selection', 'Attendance'], escape: '');
            $this->participation->events($filters)->lazy(50)->each(function (RaceEvent $event) use ($file, $filters) {
                $date = $event->formatLocal(($event->confirmedSlot ?? $event->slots->first())?->starts_at);
                foreach ($this->participation->rows($event, $filters) as $row) {
                    fputcsv($file, array_map($this->cell(...), [$event->name, $date, $event->simulator, $row['driver'], $row['availability'], $row['selection'], $row['attendance']]), escape: '');
                }
            });
            fclose($file);
        }, 'toga-participation-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function attendance(Request $request, RaceEvent $event): RedirectResponse
    {
        $data = $request->validate(['attendance' => ['required', 'array', 'max:500'], 'attendance.*' => ['nullable', Rule::in(['yes', 'no'])]]);
        $this->participation->confirmAttendance(
            $event,
            array_map(fn (?string $value) => $value === null ? null : $value === 'yes', $data['attendance']),
            $request->attributes->get('team_member')->actor(),
        );

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Attendance saved.');
    }

    /** @return array<string, string|null> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'simulator' => ['nullable', Rule::in($this->simulators->all()->pluck('name'))],
            'class' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'driver' => ['nullable', 'digits_between:1,32'],
        ]);
    }

    /** A name such as "=1+1" must not run as a formula when the file is opened in a spreadsheet. */
    private function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;
    }
}
