<?php

namespace App\Http\Controllers;

use App\Models\RaceEvent;
use App\Models\RaceEventEntry;
use App\Services\TeamEvents\AvailabilitySummary;
use App\Services\TeamEvents\Participation;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\PollPublisher;
use App\Services\TeamEvents\PollSync;
use App\Services\TeamEvents\RaceEventData;
use App\Services\TeamEvents\RaceEvents;
use App\Services\TeamEvents\Reminders;
use App\Services\TeamEvents\StintHandoff;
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

    public function show(RaceEvent $event, PollMessage $message, TeamRoster $roster, StintHandoff $stints, Participation $participation): View
    {
        $eligible = $event->isDraft() ? null : $roster->eligibleFor($event);

        return view('team.manage.show', [
            'event' => $event,
            'undelivered' => $event->notices()->where('state', 'failed')->latest('id')->limit(50)->get(),
            'names' => $eligible?->map(fn (TeamMember $member) => $member->name) ?? collect(),
            'embed' => $message->embed($event),
            'attendance' => ! $event->isCancelled() && $event->confirmedSlot?->hasStarted() ? $participation->rows($event) : null,
            // Cars this team has entered in the same simulator before, offered as suggestions.
            'knownCars' => $event->confirmedSlot ? RaceEventEntry::whereNotNull('car')
                ->whereHas('event', fn ($events) => $events->where('simulator', $event->simulator))
                ->distinct()->orderBy('car')->limit(100)->pluck('car') : collect(),
            'stintObstacle' => $stints->obstacle($event),
            'summary' => $event->isDraft() ? null : AvailabilitySummary::for($event, $eligible),
        ]);
    }

    public function edit(RaceEvent $event): View|RedirectResponse
    {
        if (! $event->isEditable() && ! $event->acceptsResponses()) {
            return redirect()->route('team.manage.show', $event);
        }

        return $this->form($event, RaceEventData::toInput($event));
    }

    public function update(Request $request, RaceEvent $event): RedirectResponse
    {
        $this->events->update($event, $this->data($request, $event), $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Event saved.');
    }

    public function publish(Request $request, RaceEvent $event, PollPublisher $publisher): RedirectResponse
    {
        $publisher->request($event, $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Publishing to Discord.');
    }

    public function confirmPosted(Request $request, RaceEvent $event, PollPublisher $publisher): RedirectResponse
    {
        $publisher->confirmPosted($event, $request->validate(['message' => ['required', 'string', 'max:200']])['message'], $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Message linked. The poll is open.');
    }

    public function confirmNotPosted(Request $request, RaceEvent $event, PollPublisher $publisher): RedirectResponse
    {
        $publisher->confirmNotPosted($event, $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'You can publish this event again.');
    }

    public function close(Request $request, RaceEvent $event): RedirectResponse
    {
        $this->events->close($event, $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Poll closed. Drivers can no longer respond.');
    }

    public function cancel(Request $request, RaceEvent $event): RedirectResponse
    {
        $this->events->cancel($event, $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Event cancelled.');
    }

    public function duplicate(Request $request, RaceEvent $event): RedirectResponse
    {
        $copy = $this->events->duplicate($event, $this->member($request)->actor());

        return redirect()->route('team.manage.edit', $copy)->with('team_status', 'Copied to a new draft. Set the new dates before publishing.');
    }

    public function sync(RaceEvent $event, PollSync $sync): RedirectResponse
    {
        RaceEvent::withLock($event->id, fn (RaceEvent $event) => $sync->queue($event));

        return redirect()->route('team.manage.show', $event)->with('team_status', 'Updating the Discord message.');
    }

    public function remind(Request $request, RaceEvent $event, Reminders $reminders): RedirectResponse
    {
        $count = $reminders->sendNow($event, $this->member($request)->actor());

        return redirect()->route('team.manage.show', $event)
            ->with('team_status', $count ? "Reminding {$count} ".str('driver')->plural($count).'.' : 'Nobody needs reminding right now.');
    }

    private function form(RaceEvent $event, array $input): View
    {
        return view('team.manage.form', ['event' => $event, 'input' => $input, 'options' => RaceEventData::options($event), 'timezones' => DateTimeZone::listIdentifiers()]);
    }

    private function data(Request $request, ?RaceEvent $event = null): RaceEventData
    {
        return RaceEventData::fromInput([
            'classes' => explode(',', (string) $request->input('class_list')),
        ] + $request->all(), $event);
    }

    private function member(Request $request): TeamMember
    {
        return $request->attributes->get('team_member');
    }
}
