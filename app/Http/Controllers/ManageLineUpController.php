<?php

namespace App\Http\Controllers;

use App\Models\RaceEvent;
use App\Models\StintPlan;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\EventThreads;
use App\Services\TeamEvents\LineUps;
use App\Services\TeamEvents\StintHandoff;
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

        return $this->done($event, 'Date confirmed. Add the cars you are entering, then choose the drivers.');
    }

    public function addEntry(Request $request, RaceEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'entry_name' => ['required', 'string', 'max:80'],
            'entry_class_id' => ['required', 'integer'],
            'entry_car' => ['nullable', 'string', 'max:120'],
        ]);
        $this->lineUps->addEntry($event, $data['entry_name'], (int) $data['entry_class_id'], $data['entry_car'] ?? null, $this->actor($request));

        return $this->done($event, 'Car added.');
    }

    public function removeEntry(Request $request, RaceEvent $event, int $entry): RedirectResponse
    {
        $this->lineUps->removeEntry($event, $entry, $this->actor($request));

        return $this->done($event, 'Car removed.');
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
