<?php

namespace App\Http\Controllers;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Services\TeamEvents\AvailabilitySummary;
use App\Services\TeamEvents\LineUps;
use App\Services\TeamEvents\Responses;
use App\Services\TeamEvents\TeamMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** A driver's view of team events: their own answers, and who else can race. */
class TeamEventController extends Controller
{
    public function index(Request $request): View
    {
        $member = $this->member($request);
        $events = RaceEvent::with([
            'slots', 'classes',
            'responses' => fn ($responses) => $responses->valid()->where('discord_user_id', $member->discordId),
        ])
            ->whereIn('status', [RaceEventStatus::Open, RaceEventStatus::Closed])
            ->whereHas('slots', fn ($slots) => $slots->where('starts_at', '>', now()))
            ->get()
            ->filter(fn (RaceEvent $event) => $member->canRespondTo($event))
            ->sortBy(fn (RaceEvent $event) => [! $event->acceptsResponses(), $event->slots->first()->starts_at]);

        return view('team.events', ['events' => $events]);
    }

    public function show(Request $request, RaceEvent $event): View
    {
        $member = $this->member($request);
        abort_if($event->isDraft(), 404);
        abort_unless($member->canRespondTo($event) || $member->isManager(), 403, 'This event is for drivers with a different team role.');

        $lineUp = $event->selections()->active()->with('entry.raceClass')->get();
        $selection = $lineUp->firstWhere('discord_user_id', $member->discordId);

        return view('team.event', [
            'selection' => $selection,
            // Only people in the line-up see it here. Managers use the management page.
            'lineUp' => $selection ? $lineUp : collect(),
            'event' => $event->load('slots', 'classes'),
            'summary' => AvailabilitySummary::for($event),
            'canRespond' => $member->canRespondTo($event),
            'answers' => $event->responses()->valid()->with('classes')->where('discord_user_id', $member->discordId)->get()->keyBy('race_event_slot_id'),
        ]);
    }

    public function respond(Request $request, RaceEvent $event, Responses $responses): RedirectResponse
    {
        $member = $this->member($request);
        abort_if($event->isDraft(), 404);
        abort_unless($member->canRespondTo($event), 403, 'This event is for drivers with a different team role.');

        $data = $request->validate([
            'poll_version' => ['required', 'integer'],
            'answers' => ['required', 'array', 'max:'.config('team_events.max_slots')],
            'answers.*.status' => ['nullable', Rule::enum(Availability::class)],
            'answers.*.classes' => ['sometimes', 'array', 'max:'.config('team_events.max_classes')],
            'answers.*.classes.*' => ['integer'],
        ]);
        if (collect($data['answers'])->contains(fn (array $answer) => blank($answer['status'] ?? null) && filled($answer['classes'] ?? null))) {
            return back()->withInput()->withErrors(['answers' => 'Choose Available or Maybe for each date where you picked a class.']);
        }
        $answers = array_filter($data['answers'], fn (array $answer) => filled($answer['status'] ?? null));
        if ($answers === []) {
            return back()->withErrors(['answers' => 'Choose an answer for at least one date.']);
        }

        // All dates are saved together or not at all.
        DB::transaction(function () use ($answers, $event, $member, $responses, $data) {
            foreach ($answers as $slotId => $answer) {
                $responses->record(
                    $event->id, (int) $slotId, $member->actor(), Availability::from($answer['status']),
                    array_map(intval(...), $answer['classes'] ?? []), (int) $data['poll_version'],
                );
            }
        });

        return redirect()->route('team.events.show', $event)->with('team_status', 'Your availability is saved. You can change it until the poll closes.');
    }

    public function answerPlace(Request $request, RaceEvent $event, LineUps $lineUps): RedirectResponse
    {
        $accepts = $request->validate(['answer' => ['required', Rule::in(['accept', 'withdraw'])]])['answer'] === 'accept';
        $lineUps->answer($event, $this->member($request), $accepts);

        return redirect()->route('team.events.show', $event)->with('team_status', $accepts ? 'Your place is confirmed.' : 'You have withdrawn. The event manager has been told.');
    }

    private function member(Request $request): TeamMember
    {
        return $request->attributes->get('team_member');
    }
}
