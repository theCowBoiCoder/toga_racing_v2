<?php

namespace App\Http\Controllers;

use App\Models\RaceEvent;
use App\Models\StintPlan;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\EventThreads;
use App\Services\TeamEvents\LineUps;
use App\Services\TeamEvents\StintHandoff;
use App\Services\TeamEvents\TeamChannels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Manager-only. Access is enforced by the `team:manager` middleware. */
class ManageLineUpController extends Controller
{
    public function __construct(private readonly LineUps $lineUps) {}

    public function confirm(Request $request, RaceEvent $event): RedirectResponse
    {
        $this->lineUps->confirm($event, $request->validate(['slot_id' => ['required', 'integer']])['slot_id'], $this->actor($request));

        return $this->done($event, 'Date confirmed. Now create your teams from the drivers who can race.');
    }

    public function addEntry(Request $request, RaceEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'entry_name' => ['required', 'string', 'max:80'],
            'entry_class_id' => ['required', 'integer'],
            'entry_number' => ['required', 'string', 'regex:/^\d{1,3}$/D'],
            'entry_car' => ['required', 'string', 'max:120'],
            'entry_drivers' => ['nullable', 'array', 'max:100'],
            'entry_drivers.*' => ['string', 'max:32'],
            'entry_channel' => ['nullable', 'boolean'],
            'line_up_version' => ['required', 'integer'],
        ], ['entry_number.regex' => 'The team number must be 1 to 3 digits.'], ['entry_name' => 'team name', 'entry_number' => 'team number', 'entry_class_id' => 'class', 'entry_car' => 'car']);
        $withChannel = (bool) ($data['entry_channel'] ?? false);
        $count = $this->lineUps->createTeam($event, $data['entry_name'], $data['entry_number'], (int) $data['entry_class_id'], $data['entry_car'],
            array_values($data['entry_drivers'] ?? []), (int) $data['line_up_version'], $withChannel, $this->actor($request));

        return $this->done($event, 'Team created.'.($count ? " Telling {$count} ".str('driver')->plural($count).' privately.' : '').($withChannel ? ' Its Discord channel is being created.' : ''));
    }

    public function removeEntry(Request $request, RaceEvent $event, int $entry): RedirectResponse
    {
        $removed = $this->lineUps->removeEntry($event, $entry, $this->actor($request));

        return $this->done($event, 'Team removed.'.($removed->channel_id ? ' Its channel is still in Discord. Delete it there if you no longer need it.' : ''));
    }

    public function save(Request $request, RaceEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'line_up_version' => ['required', 'integer'],
            'drivers' => ['required', 'array', 'max:500'],
            'drivers.*.place' => ['nullable', 'string', 'max:40'],
            'drivers.*.reason' => ['nullable', 'string', 'max:300'],
        ]);
        $choices = array_map(fn (array $choice) => ['place' => (string) ($choice['place'] ?? ''), 'reason' => $choice['reason'] ?? null], $data['drivers']);
        $count = $this->lineUps->save($event, $choices, (int) $data['line_up_version'], $this->actor($request));

        return $this->done($event, $count ? "Line-up saved. Telling {$count} ".str('driver')->plural($count).' privately.' : 'Nothing in the line-up changed.');
    }

    public function startThread(Request $request, RaceEvent $event, EventThreads $threads): RedirectResponse
    {
        $threads->request($event, $this->actor($request));

        return $this->done($event, 'Updating the discussion thread.');
    }

    public function startChannel(Request $request, RaceEvent $event, int $entry, TeamChannels $channels): RedirectResponse
    {
        $channels->request($event, $entry, $this->actor($request));

        return $this->done($event, 'Updating the team channel.');
    }

    public function startStintPlan(Request $request, RaceEvent $event, int $entry, StintHandoff $handoff): RedirectResponse
    {
        $handoff->start($event, $entry, $this->actor($request));

        return redirect()->route('team.manage.stint-plan', [$event, $entry]);
    }

    public function showStintPlan(RaceEvent $event, int $entry, StintHandoff $handoff): View
    {
        $plan = StintPlan::find($event->entries()->findOrFail($entry)->stint_plan_id) ?? abort(404);

        return view('stint-planner', ['handoff' => $handoff->forPlanner($event, $plan)]);
    }

    private function done(RaceEvent $event, string $status): RedirectResponse
    {
        return redirect()->to(route('team.manage.show', $event).'#line-up')->with('team_status', $status);
    }

    private function actor(Request $request): Actor
    {
        return $request->attributes->get('team_member')->actor();
    }
}
