<?php

namespace Tests\Feature\TeamEvents;

use App\Models\RaceEvent;
use Illuminate\Testing\TestResponse;

class SimulatorRoutingTest extends TeamEventsTestCase
{
    private const WEB = [
        'name' => '6 Hours of Spa', 'race_type' => 'endurance', 'track' => 'Spa', 'timezone' => 'Europe/London',
        'class_list' => 'GT3', 'slots' => [['at' => '2026-10-24T19:00']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('team_events.driver_roles', [['id' => '800', 'label' => 'iRacing'], ['id' => '801', 'label' => 'Le Mans Ultimate']]);
        config()->set('team_events.channels', [['id' => '610', 'label' => 'iRacing'], ['id' => '620', 'label' => 'le mans ultimate']]);
    }

    public function test_the_simulator_decides_the_channel_and_drivers(): void
    {
        $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), self::WEB + ['simulator' => 'iRacing'])->assertSessionHasNoErrors();
        $this->assertRouted('610', '800');

        $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), self::WEB + ['simulator' => 'Le Mans Ultimate', 'discord_channel_id' => '610', 'audience_role_id' => '800']);
        $event = $this->assertRouted('620', '801');
        $this->assertFalse($this->member('2000')->canRespondTo($event));
        $this->assertTrue($this->member('2001')->canRespondTo($event));

        $this->signedInAs(self::MANAGER)->post(route('team.manage.publish', $event));
        $this->assertStringContainsString('<@&801>', $this->discordCalls('POST', '#/channels/620/messages$#')[0]['content']);
    }

    public function test_slash_commands_follow_the_same_rule(): void
    {
        $this->command('create', ['simulator' => 'Le Mans Ultimate']);
        $event = $this->assertRouted('620', '801');
        $this->command('edit', ['event' => (string) $event->id, 'simulator' => 'iRacing']);
        $this->assertRouted('610', '800');
    }

    public function test_a_simulator_without_its_own_channel_needs_one_chosen(): void
    {
        $other = ['simulator' => 'Assetto Corsa Competizione'];
        $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), self::WEB + $other)->assertSessionHasErrors('discord_channel_id');
        $this->assertStringContainsString('Choose one of the configured Discord channels', $this->command('create', $other)->json('data.content'));
        $this->assertDatabaseCount('race_events', 0);

        $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), self::WEB + $other + ['discord_channel_id' => '610']);
        $this->assertRouted('610', null);
    }

    public function test_a_live_poll_cannot_move_to_another_simulators_channel(): void
    {
        $event = RaceEvent::factory()->open()->create(['simulator' => 'iRacing', 'discord_channel_id' => '610', 'audience_role_id' => '800']);
        $this->assertStringContainsString('cannot change once a poll is published', $this->command('edit', ['event' => (string) $event->id, 'simulator' => 'Le Mans Ultimate'])->json('data.content'));
        $this->assertSame('iRacing', $event->fresh()->simulator);
    }

    private function assertRouted(string $channel, ?string $role): RaceEvent
    {
        $event = RaceEvent::latest('id')->firstOrFail();
        $this->assertSame([$channel, $role], [$event->discord_channel_id, $event->audience_role_id]);

        return $event;
    }

    private function command(string $subcommand, array $options): TestResponse
    {
        if ($subcommand === 'create') {
            $options += ['name' => '6 Hours of Spa', 'type' => 'endurance', 'track' => 'Spa', 'classes' => 'GT3', 'dates' => '2026-10-24 19:00'];
        }

        return $this->interact(['type' => 2, 'data' => ['name' => 'race-event', 'options' => [[
            'name' => $subcommand, 'type' => 1, 'options' => array_map(fn ($name, $value) => compact('name', 'value'), array_keys($options), $options),
        ]]]], self::MANAGER)->assertOk();
    }
}
