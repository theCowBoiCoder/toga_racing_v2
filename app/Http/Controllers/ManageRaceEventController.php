<?php

namespace App\Http\Controllers;

use App\Models\RaceEvent;
use App\Services\TeamEvents\AvailabilitySummary;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\PollPublisher;
use App\Services\TeamEvents\RaceEventData;
use App\Services\TeamEvents\RaceEvents;
use App\Services\TeamEvents\TeamMember;
use App\Services\TeamEvents\TeamRoster;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Manager-only event administration. Access is enforced by the `team:manager` middleware. */
class ManageRaceEventController extends Controller
{
    public function __construct(private readonly RaceEvents $events) {}

    public function index(): View
    {
        return view('team.manage.index', [
            'events' => RaceEvent::with('slots', 'classes')->latest('id')->paginate(25),
        ]);
    }

    public function create(): View
    {
        return $this->form(new RaceEvent, [
            'timezone' => config('team_events.default_timezone'),
            'slots' => [['at' => null]],
            'classes' => [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $event = $this->events->createDraft($this->data($request), $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Draft saved. Check the preview before you publish it.');
    }

    public function show(RaceEvent $event, PollMessage $message, TeamRoster $roster): View
    {
        return view('team.manage.show', [
            'event' => $event,
            'embed' => $message->embed($event),
            'summary' => $event->isDraft() ? null : AvailabilitySummary::for($event, $roster->eligibleFor($event)),
        ]);
    }

    public function edit(RaceEvent $event): View|RedirectResponse
    {
        if (! $event->isEditable()) {
            return redirect()->route('team.manage.show', $event);
        }

        return $this->form($event, RaceEventData::toInput($event));
    }

    public function update(Request $request, RaceEvent $event): RedirectResponse
    {
        $this->events->update($event, $this->data($request), $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Event saved.');
    }

    public function publish(RaceEvent $event, PollPublisher $publisher): RedirectResponse
    {
        $publisher->request($event);

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Publishing to Discord.');
    }

    public function confirmPosted(Request $request, RaceEvent $event, PollPublisher $publisher): RedirectResponse
    {
        $publisher->confirmPosted($event, $request->validate(['message' => ['required', 'string', 'max:200']])['message']);

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Message linked. The poll is open.');
    }

    public function confirmNotPosted(RaceEvent $event, PollPublisher $publisher): RedirectResponse
    {
        $publisher->confirmNotPosted($event);

        return redirect()->route('team.manage.show', $event)->with('team_status', 'You can publish this event again.');
    }

    private function form(RaceEvent $event, array $input): View
    {
        return view('team.manage.form', ['event' => $event, 'input' => $input, 'timezones' => DateTimeZone::listIdentifiers()]);
    }

    private function data(Request $request): RaceEventData
    {
        return RaceEventData::fromInput([
            'classes' => explode(',', (string) $request->input('class_list')),
        ] + $request->all());
    }

    private function member(Request $request): TeamMember
    {
        return $request->attributes->get('team_member');
    }
}
