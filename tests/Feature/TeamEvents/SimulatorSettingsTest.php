<?php

namespace Tests\Feature\TeamEvents;

use App\Models\RaceEvent;
use App\Models\RaceEventSimulator;
use App\Services\TeamEvents\CommandRegistration;
use App\Services\TeamEvents\ManagerCommands;
use App\Services\TeamEvents\SimulatorSettings;
use App\Services\TeamEvents\StintHandoff;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

class SimulatorSettingsTest extends TeamEventsTestCase
{
    private const WEB = [
        'name' => '6 Hours of Spa', 'race_type' => 'endurance', 'track' => 'Spa', 'timezone' => 'Europe/London',
        'class_list' => 'GT3', 'slots' => [['at' => '2026-10-24T19:00']],
    ];

    /** HTTP status Discord gives for its role and channel lists. */
    private int $listStatus = 200;

    private int $commandStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('team_events.driver_roles', [['id' => '800', 'label' => 'iRacing'], ['id' => '801', 'label' => 'Le Mans Ultimate'], ['id' => '802', 'label' => 'Academy']]);
        config()->set('team_events.channels', [['id' => '610', 'label' => 'iRacing'], ['id' => '620', 'label' => 'Le Mans Ultimate'], ['id' => '600', 'label' => 'Race polls']]);
        $this->discord = fn (Request $request) => match (true) {
            str_ends_with($request->url(), '/guilds/900/roles') => Http::response([
                ['id' => '900', 'name' => '@everyone', 'position' => 0],
                ['id' => '800', 'name' => 'iRacing drivers', 'position' => 1],
                ['id' => '803', 'name' => 'ACC drivers', 'position' => 3],
                ['id' => '804', 'name' => 'Some bot', 'position' => 2, 'managed' => true],
            ], $this->listStatus),
            str_ends_with($request->url(), '/guilds/900/channels') => Http::response([
                ['id' => '50', 'name' => 'Racing', 'type' => 4, 'position' => 1],
                ['id' => '610', 'name' => 'iracing-polls', 'type' => 0, 'position' => 1, 'parent_id' => '50'],
                ['id' => '630', 'name' => 'acc-polls', 'type' => 5, 'position' => 2, 'parent_id' => '50'],
                ['id' => '640', 'name' => 'Voice', 'type' => 2, 'position' => 3],
            ], $this->listStatus),
            str_ends_with($request->url(), '/commands') => Http::response(['message' => 'x'], $this->commandStatus),
            default => null,
        };
    }

    public function test_only_managers_can_see_or_change_simulators(): void
    {
        $url = route('team.manage.simulators');
        $this->get($url)->assertRedirect(route('team.sign-in'));
        foreach ([self::DRIVER, '3000'] as $user) {
            $this->signedInAs($user)->get($url)->assertForbidden();
            $this->signedInAs($user)->put($url, $this->values())->assertForbidden();
            $this->signedInAs($user)->post(route('team.manage.simulators.command'))->assertForbidden();
        }
        $this->assertDatabaseCount('race_event_simulators', 0);
    }

    public function test_environment_settings_apply_until_the_first_save_which_keeps_every_simulator(): void
    {
        $this->page()->assertSee('come from the server configuration')->assertSee('Assetto Corsa Competizione');
        $this->assertDatabaseCount('race_event_simulators', 0);
        $before = ManagerCommands::definition();

        $this->save('iRacing')->assertSessionHasNoErrors();

        $this->assertSame([
            ['iRacing', '800', '610'], ['Le Mans Ultimate', '801', '620'], ['Assetto Corsa Competizione', null, null],
        ], RaceEventSimulator::orderBy('id')->get()->map(fn ($simulator) => [$simulator->name, $simulator->driver_role_id, $simulator->discord_channel_id])->all());
        $this->page()->assertDontSee('come from the server configuration')->assertSee('Last changed by Member 1000');
        $ids = fn (array $choices) => collect($choices)->pluck('value')->sort()->values()->all();
        foreach ([0, 1] as $subcommand) {
            foreach (['simulator', 'channel', 'audience'] as $option) {
                $this->assertSame($ids($this->commandChoices($option, $before, $subcommand)), $ids($this->commandChoices($option, null, $subcommand)));
            }
        }

        // The database has taken over, but shared roles and channels still come from .env.
        config()->set('team_events.driver_roles', [['id' => '899', 'label' => 'iRacing'], ['id' => '802', 'label' => 'Academy']]);
        $this->assertEqualsCanonicalizing(['802', '800', '801'], $this->settings()->driverRoleIds());
    }

    public function test_roles_and_channels_are_offered_by_name(): void
    {
        $this->page()->assertSee('@ACC drivers')->assertSee('#acc-polls (Racing)')
            ->assertDontSee('@everyone')->assertDontSee('Some bot')->assertDontSee('#Voice')
            ->assertSee('Not found in Discord (801)');
    }

    public function test_a_new_simulator_decides_where_its_events_go(): void
    {
        $this->save(null, ['name' => 'Rennsport', 'driver_role_id' => '803', 'discord_channel_id' => '630'])->assertSessionHasNoErrors();
        $this->assertContains('Rennsport', array_column($this->commandChoices('simulator'), 'value'));

        $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), self::WEB + ['simulator' => 'Rennsport'])->assertSessionHasNoErrors();
        $event = RaceEvent::sole();
        $this->assertSame(['630', '803'], [$event->discord_channel_id, $event->audience_role_id]);

        $this->members['2002'] = ['803'];
        $this->signedInAs('2002')->get(route('team.events'))->assertOk();
    }

    public function test_invalid_choices_are_refused(): void
    {
        $this->save('iRacing', ['driver_role_id' => '900'])->assertSessionHasErrors('driver_role_id');
        $this->save('iRacing', ['driver_role_id' => '804'])->assertSessionHasErrors('driver_role_id');
        $this->save('iRacing', ['discord_channel_id' => '640'])->assertSessionHasErrors('discord_channel_id');
        $this->save(null, ['name' => 'IRACING'])->assertSessionHasErrors('name');
        $this->save('Le Mans Ultimate', ['name' => 'iracing'])->assertSessionHasErrors('name');
        $this->save('Gone', ['name' => 'Gone'])->assertSessionHasErrors('name');
        $this->save(null, ['name' => str_repeat('x', 41)])->assertSessionHasErrors('name');
        $this->assertDatabaseCount('race_event_simulators', 0);
    }

    public function test_no_more_simulators_can_be_on_than_discord_can_list(): void
    {
        config()->set('team_events.simulators', array_map(fn (int $number) => "Sim {$number}", range(1, 25)));
        $this->save(null, ['name' => 'One more'])->assertSessionHasErrors('name');
        $this->save(null, ['name' => 'One more', 'is_active' => '0'])->assertSessionHasNoErrors();
        $this->assertCount(25, $this->commandChoices('simulator'));
        $this->assertLessThanOrEqual(25, count($this->commandChoices('channel')));
    }

    public function test_names_can_be_changed_while_discord_is_unavailable_but_roles_and_channels_cannot(): void
    {
        $this->listStatus = 503;
        $this->page()->assertSee('Discord did not supply its roles or channels')->assertSee('Unchanged (800)');

        $this->save('iRacing', ['driver_role_id' => '803'])->assertSessionHasErrors('driver_role_id');
        $this->assertDatabaseCount('race_event_simulators', 0);

        // Disabled fields are not sent.
        $this->signedInAs(self::MANAGER)->put(route('team.manage.simulators.save'), ['current' => 'iRacing', 'name' => 'iRacing 2', 'is_active' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('race_event_simulators', ['name' => 'iRacing 2', 'driver_role_id' => '800', 'discord_channel_id' => '610']);
    }

    public function test_turning_a_simulator_off_only_affects_new_events(): void
    {
        $open = RaceEvent::factory()->open()->create(['audience_role_id' => '800', 'discord_channel_id' => '610', 'discord_message_id' => '5000']);
        $draft = RaceEvent::factory()->create(['audience_role_id' => '800', 'discord_channel_id' => '610']);
        $history = RaceEvent::factory()->create(['status' => 'closed', 'name' => 'Old race']);

        $this->save('iRacing', ['is_active' => '0'])->assertSessionHasNoErrors();

        $this->assertNotContains('iRacing', array_column($this->commandChoices('simulator'), 'value'));
        $this->signedInAs(self::MANAGER)->get(route('team.manage.create'))->assertDontSee('<option >iRacing</option>', false);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.store'), self::WEB + ['simulator' => 'iRacing', 'discord_channel_id' => '600'])->assertSessionHasErrors('simulator');

        $this->signedInAs('2000')->post(route('team.events.respond', $open), ['poll_version' => 1, 'answers' => [$open->slots->first()->id => ['status' => 'available']]])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('race_event_responses', 1);
        foreach ([$open, $draft] as $event) {
            $this->signedInAs(self::MANAGER)->get(route('team.manage.edit', $event))->assertOk()->assertSee('iRacing');
            $this->signedInAs(self::MANAGER)->put(route('team.manage.update', $event), self::WEB + ['simulator' => 'iRacing'])->assertSessionHasNoErrors();
            $this->assertSame(['6 Hours of Spa', '610', '800'], array_values($event->fresh()->only('name', 'discord_channel_id', 'audience_role_id')));
        }
        $this->signedInAs(self::MANAGER)->get(route('team.manage.participation', ['simulator' => 'iRacing']))->assertOk()->assertSee($history->name);
    }

    public function test_a_new_role_and_channel_leave_published_polls_where_they_are(): void
    {
        $open = RaceEvent::factory()->open()->create(['audience_role_id' => '800', 'discord_channel_id' => '610', 'discord_message_id' => '5000']);
        $draft = RaceEvent::factory()->create(['audience_role_id' => '800', 'discord_channel_id' => '610']);
        $this->save('iRacing', ['driver_role_id' => '803', 'discord_channel_id' => '630'])->assertSessionHasNoErrors();

        $this->assertTrue($this->member('2000')->canRespondTo($open));
        $this->assertStringContainsString('Event updated', $this->interact(['type' => 2, 'data' => ['name' => 'race-event', 'options' => [[
            'name' => 'edit', 'options' => [['name' => 'event', 'value' => (string) $open->id], ['name' => 'name', 'value' => 'Renamed']],
        ]]]], self::MANAGER)->json('data.content'));
        $this->assertSame(['610', '800'], array_values($open->fresh()->only('discord_channel_id', 'audience_role_id')));

        $this->signedInAs(self::MANAGER)->put(route('team.manage.update', $draft), self::WEB + ['simulator' => 'iRacing'])->assertSessionHasNoErrors();
        $this->assertSame(['630', '803'], array_values($draft->fresh()->only('discord_channel_id', 'audience_role_id')));
        $this->signedInAs(self::MANAGER)->post(route('team.manage.duplicate', $open));
        $this->assertSame(['630', '803'], array_values(RaceEvent::latest('id')->first()->only('discord_channel_id', 'audience_role_id')));

        // Once the race is over, the old role is no longer a driver role.
        $this->travelTo('2026-11-30 12:00:00');
        $this->assertNotContains('800', $this->settings()->driverRoleIds());
    }

    public function test_renaming_carries_existing_events_and_the_stint_planner_along(): void
    {
        $open = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
        $open->update(['confirmed_slot_id' => $open->slots->first()->id]);
        $other = RaceEvent::factory()->create(['simulator' => 'Le Mans Ultimate']);
        $this->save('iRacing', ['name' => 'iRacing (PC)'])->assertSessionHasNoErrors();

        $this->assertSame(['iRacing (PC)', 'Le Mans Ultimate'], [$open->fresh()->simulator, $other->fresh()->simulator]);
        $this->assertStringContainsString('iRacing (PC)', $this->discordCalls('PATCH', '#/messages/5000$#')[0]['embeds'][0]['description']);
        $this->assertNull(app(StintHandoff::class)->obstacle($open->fresh()));
    }

    public function test_a_change_is_sent_to_discord_and_a_failure_can_be_retried(): void
    {
        $registered = fn () => $this->discordCalls('POST', '#/applications/555/guilds/900/commands$#');
        $this->save('iRacing');
        $count = count($registered());
        $this->save('iRacing');
        $this->assertCount($count, $registered(), 'Saving without a change sends nothing.');

        $this->commandStatus = 403;
        $this->save('iRacing', ['is_active' => '0'])->assertSessionHasNoErrors();
        $this->assertTrue(app(CommandRegistration::class)->isOutdated());
        $this->page()->assertSee('Discord menus are being updated');

        $this->commandStatus = 200;
        $this->signedInAs(self::MANAGER)->post(route('team.manage.simulators.command'));
        $this->page()->assertDontSee('Discord menus are being updated');
        $sent = collect($registered())->last()->data();
        $this->assertNotContains('iRacing', array_column($this->commandChoices('simulator', $sent), 'value'));
    }

    public function test_a_manager_can_set_the_first_driver_role_but_never_the_manager_roles(): void
    {
        config()->set('team_events.driver_roles', []);
        $this->signedInAs(self::DRIVER)->get(route('team.events'))->assertForbidden();
        $this->save('iRacing', ['driver_role_id' => '800', 'manager_roles' => ['800']])->assertSessionHasNoErrors();
        $this->signedInAs(self::DRIVER)->get(route('team.events'))->assertOk();
        $this->signedInAs(self::DRIVER)->get(route('team.manage.simulators'))->assertForbidden();
    }

    private function settings(): SimulatorSettings
    {
        $this->app->forgetScopedInstances();

        return app(SimulatorSettings::class);
    }

    private function page(): TestResponse
    {
        $this->app->forgetScopedInstances();

        return $this->signedInAs(self::MANAGER)->get(route('team.manage.simulators'))->assertOk();
    }

    private function values(array $changes = []): array
    {
        return $changes + ['name' => 'New', 'is_active' => '1', 'driver_role_id' => '', 'discord_channel_id' => ''];
    }

    private function save(?string $current, array $changes = []): TestResponse
    {
        $this->app->forgetScopedInstances();
        $existing = $current ? app(SimulatorSettings::class)->find($current)?->only('name', 'driver_role_id', 'discord_channel_id') : null;

        return $this->signedInAs(self::MANAGER)->put(route('team.manage.simulators.save'), ['current' => $current] + $changes + $this->values($existing ?? []));
    }

    /** @return list<array{name: string, value: string}> */
    private function commandChoices(string $option, ?array $definition = null, int $subcommand = 0): array
    {
        if ($definition === null) {
            $this->settings();
        }

        return collect(($definition ?? ManagerCommands::definition())['options'][$subcommand]['options'])->firstWhere('name', $option)['choices'];
    }
}
