<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Models\RaceEvent;
use App\Models\RaceEventNotice;
use App\Services\TeamEvents\AvailabilitySummary;

class RolloutTest extends TeamEventsTestCase
{
    public function test_an_event_runs_from_slash_command_to_deadline_across_a_clock_change(): void
    {
        $this->interact(['type' => 2, 'data' => ['name' => 'race-event', 'options' => [['name' => 'create', 'options' => [
            ['name' => 'name', 'value' => 'Petit Le Mans'], ['name' => 'simulator', 'value' => 'iRacing'], ['name' => 'type', 'value' => 'endurance'],
            ['name' => 'track', 'value' => 'Road Atlanta'], ['name' => 'classes', 'value' => 'GT3,LMP2'],
            ['name' => 'dates', 'value' => '2026-10-24 19:00, 2026-10-31 19:00'], ['name' => 'deadline', 'value' => '2026-10-20 20:00'],
        ]]]]], self::MANAGER)->assertOk();
        $event = RaceEvent::sole();
        $this->press(self::MANAGER, "race:publish:{$event->id}");
        $event->refresh();
        [$first, $second] = $event->slots;
        $this->assertSame(['2026-10-24 18:00', '2026-10-31 19:00'], [$first->starts_at->format('Y-m-d H:i'), $second->starts_at->format('Y-m-d H:i')], 'Same local time, different UTC time either side of the clock change.');

        $this->press('2000', "race:set:{$event->id}:1:{$first->id}:available");
        $this->signedInAs('2001')->post(route('team.events.respond', $event), ['poll_version' => 1, 'answers' => [$first->id => ['status' => 'maybe'], $second->id => ['status' => 'available']]]);
        $summary = AvailabilitySummary::for($event->fresh());
        $this->assertSame([1, 1], [$summary->slots[$first->id]->count(Availability::Available), $summary->slots[$first->id]->count(Availability::Maybe)]);

        $this->signedInAs(self::MANAGER)->post(route('team.manage.remind', $event));
        $this->assertSame(['2000'], RaceEventNotice::pluck('discord_user_id')->all());

        $this->members['2000'] = [];
        $this->assertStringContainsString('Only TOGA Racing team members', $this->press('2000', "race:set:{$event->id}:1:{$second->id}:available")->json('data.content'));

        $this->travelTo('2026-10-20 19:00:00');
        $this->artisan('race-events:close-expired');
        $edits = $this->discordCalls('PATCH', '#/messages/5000$#');
        $this->assertStringContainsString('Closed', end($edits)['embeds'][0]['title']);
        $this->assertSame([], end($edits)['components']);
        $this->assertCount(1, $this->discordCalls('POST', '#/channels/600/messages$#'));
    }

    public function test_switching_the_feature_off_leaves_the_rest_of_the_site_working(): void
    {
        $event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
        config()->set('team_events.enabled', false);

        $this->signedInAs(self::MANAGER)->get(route('team.manage.index'))->assertNotFound();
        $this->signedInAs(self::DRIVER)->get(route('team.events'))->assertNotFound();
        $this->get(route('team.sign-in'))->assertNotFound();
        $this->press(self::DRIVER, "race:set:{$event->id}:1:{$event->slots->first()->id}:available");
        $this->assertDatabaseCount('race_event_responses', 0);
        foreach (['home', 'results', 'gallery', 'news', 'join', 'partners', 'stint-planner'] as $page) {
            $this->get(route($page))->assertOk();
        }
    }

    public function test_everything_is_off_by_default(): void
    {
        $defaults = require config_path('team_events.php');
        $this->assertFalse($defaults['enabled']);
        $this->assertFalse($defaults['publishing_enabled']);
        $this->assertSame(0, $defaults['reminder_hours']);
        $this->assertSame([[], [], []], [$defaults['manager_roles'], $defaults['driver_roles'], $defaults['channels']]);
    }
}
