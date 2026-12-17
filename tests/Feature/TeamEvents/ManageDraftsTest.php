<?php

namespace Tests\Feature\TeamEvents;

use App\Models\RaceEvent;
use App\Services\TeamEvents\PollMessage;

class ManageDraftsTest extends TeamEventsTestCase
{
    public function test_a_manager_can_create_preview_and_edit_a_draft(): void
    {
        $this->signedInAs(self::MANAGER)->get(route('team.manage.create'))->assertOk()->assertSee('Endurance only');
        $response = $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), $this->formInput());
        $event = RaceEvent::sole();

        $response->assertRedirect(route('team.manage.show', $event));
        $this->assertSame(['1000', 'Member 1000', '600', '801'], [$event->created_by_discord_id, $event->created_by_discord_name, $event->discord_channel_id, $event->audience_role_id]);
        $this->assertSame(['GT3', 'LMP2'], $event->classes->pluck('name')->all());

        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $event))->assertOk()
            ->assertSee('6 Hours of Spa')->assertSee('Sat 24 Oct 2026, 19:00 BST')->assertSee('Sat 7 Nov 2026, 19:00 GMT')
            ->assertSee('Race polls')->assertDontSee('&lt;t:', false);

        $this->signedInAs(self::MANAGER)->get(route('team.manage.edit', $event))->assertOk()->assertSee('2026-10-24T19:00');
        $this->signedInAs(self::MANAGER)->put(route('team.manage.update', $event), $this->formInput(['name' => 'Renamed', 'class_list' => 'GT3']))
            ->assertRedirect(route('team.manage.show', $event));
        $this->assertSame('Renamed', $event->fresh()->name);
        $this->assertCount(1, $event->fresh()->classes);
        $this->signedInAs(self::MANAGER)->get(route('team.manage.index'))->assertOk()->assertSee('Renamed');
        $this->assertSame([], $this->discordCalls('POST', '#.*#'));
    }

    public function test_invalid_input_gives_clear_feedback_and_keeps_what_was_typed(): void
    {
        $create = route('team.manage.create');
        $this->signedInAs(self::MANAGER)->from($create)->post(route('team.manage.store'), $this->formInput([
            'slots' => [['at' => '2026-10-25T01:30']], 'discord_channel_id' => '999', 'audience_role_id' => '999', 'class_list' => ' , ',
        ]))->assertRedirect($create)->assertSessionHasErrors(['discord_channel_id', 'audience_role_id', 'classes']);

        $this->signedInAs(self::MANAGER)->from($create)->followingRedirects()->post(route('team.manage.store'), $this->formInput(['slots' => [['at' => '2026-10-25T01:30']], 'response_deadline' => '2027-03-28T01:30']))
            ->assertOk()->assertSee('does not exist')->assertSee('happens twice')->assertSee('Which one?')->assertSee('2026-10-25T01:30')->assertSee('value="GT3, LMP2"', false);

        $this->assertDatabaseCount('race_events', 0);
    }

    public function test_drivers_and_visitors_cannot_reach_management_pages(): void
    {
        $event = RaceEvent::factory()->create();
        foreach ([['get', 'index', []], ['get', 'create', []], ['post', 'store', []], ['get', 'show', $event], ['get', 'edit', $event], ['put', 'update', $event]] as [$method, $name, $parameters]) {
            $this->signedInAs(self::DRIVER)->{$method}(route("team.manage.{$name}", $parameters))->assertForbidden();
            $this->flushSession();
            $this->{$method}(route("team.manage.{$name}", $parameters))->assertRedirect(route('team.sign-in'));
        }
        $this->get('/team/manage/99999')->assertRedirect(route('team.sign-in'));
    }

    public function test_user_text_cannot_inject_discord_formatting_or_mentions(): void
    {
        $event = RaceEvent::factory()->create(['name' => '@everyone [click](https://evil.example) **now**']);
        $title = app(PollMessage::class)->embed($event)['title'];

        $this->assertStringNotContainsString('@everyone', $title);
        $this->assertStringContainsString('\\[click\\]', $title);
        $this->assertStringContainsString('\\*\\*now', $title);
    }

    private function formInput(array $overrides = []): array
    {
        return $overrides + [
            'name' => '6 Hours of Spa', 'simulator' => 'iRacing', 'race_type' => 'endurance', 'track' => 'Spa-Francorchamps',
            'duration_minutes' => '360', 'timezone' => 'Europe/London', 'required_drivers' => '3', 'class_list' => 'GT3, LMP2',
            'response_deadline' => '2026-10-20T20:00', 'discord_channel_id' => '600', 'audience_role_id' => '801',
            'slots' => [['at' => '2026-10-24T19:00'], ['at' => '2026-11-07T19:00'], ['at' => '']],
        ];
    }
}
