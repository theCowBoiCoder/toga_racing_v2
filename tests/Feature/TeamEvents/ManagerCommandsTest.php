<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\ManagerCommands;
use App\Services\TeamEvents\Responses;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

class ManagerCommandsTest extends TeamEventsTestCase
{
    private const CREATE = [
        'name' => '6 Hours of Spa', 'simulator' => 'iRacing', 'type' => 'endurance', 'track' => 'Spa', 'classes' => 'GT3, LMP2',
        'dates' => '2026-10-24 19:00, 2026-10-25 01:30 second', 'deadline' => '2026-10-20 20:00', 'drivers-needed' => 3,
    ];

    public function test_a_manager_can_create_and_publish_without_the_website(): void
    {
        $reply = $this->run_('create', self::CREATE);
        $event = RaceEvent::sole();
        $reply->assertJsonPath('type', 4)->assertJsonPath('data.flags', 64)->assertJsonPath('data.components.0.components.0.custom_id', "race:publish:{$event->id}");
        $this->assertTrue($event->isDraft());
        $this->assertSame(['2026-10-24 18:00', '2026-10-25 01:30'], $event->slots->map(fn ($slot) => $slot->starts_at->format('Y-m-d H:i'))->all());
        $this->assertSame(['600', 3], [$event->discord_channel_id, $event->required_drivers]);

        $this->press(self::MANAGER, "race:publish:{$event->id}")->assertJsonPath('type', 7);
        $this->assertSame(RaceEventStatus::Open, $event->fresh()->status);
    }

    public function test_a_manager_can_run_the_whole_lifecycle(): void
    {
        $event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
        $id = (string) $event->id;

        $this->run_('edit', ['event' => $id, 'name' => 'Renamed'])->assertJsonPath('data.flags', 64);
        $this->assertSame(['Renamed', 'Spa-Francorchamps'], [$event->fresh()->name, $event->fresh()->track]);
        $this->assertStringContainsString('Renamed', $this->run_('list')->json('data.content'));
        $this->run_('close', ['event' => $id]);
        $this->assertSame(RaceEventStatus::Closed, $event->fresh()->status);
        $this->run_('duplicate', ['event' => $id]);
        $this->assertTrue(RaceEvent::latest('id')->first()->isDraft());

        $this->assertSame("race:cancel:{$id}", $this->run_('cancel', ['event' => $id])->json('data.components.0.components.0.custom_id'));
        $this->assertFalse($event->fresh()->isCancelled(), 'Cancelling asks first.');
        $this->press(self::MANAGER, "race:cancel:{$id}")->assertJsonPath('type', 7);
        $this->assertTrue($event->fresh()->isCancelled());
        $this->assertSame('Member 1000', $event->audits()->first()->actor_name);
    }

    public function test_viewing_an_event_defers_then_sends_named_answers_privately(): void
    {
        $event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
        app(Responses::class)->record($event->id, $event->slots->first()->id, new Actor('2000', 'Member 2000'), Availability::Available, null, 1);

        $this->run_('view', ['event' => (string) $event->id])->assertExactJson(['type' => 5, 'data' => ['flags' => 64]]);
        $reply = $this->discordCalls('PATCH', '#/webhooks/555/interaction-token/messages/@original$#')[0];
        $this->assertStringContainsString('Best attended', $reply['content']);
        $this->assertSame('Member 2000', $reply['embeds'][0]['fields'][0]['value']);
        $this->assertSame('Member 2001', $reply['embeds'][0]['fields'][3]['value']);
    }

    public function test_mistakes_are_explained_and_change_nothing(): void
    {
        $reply = $this->run_('create', ['dates' => '2026-10-25 01:30, tomorrow'] + self::CREATE);
        $this->assertStringContainsString('happens twice', $reply->json('data.content'));
        $this->assertStringContainsString('"tomorrow" is not a valid date', $reply->json('data.content'));
        $this->assertStringContainsString('Choose an event', $this->run_('close', ['event' => 'Spa'])->json('data.content'));
        $this->assertStringContainsString('Only an open poll', $this->run_('close', ['event' => (string) RaceEvent::factory()->create()->id])->json('data.content'));
        $this->assertDatabaseCount('race_events', 1);
    }

    public function test_drivers_cannot_use_manager_commands_buttons_or_suggestions(): void
    {
        $event = RaceEvent::factory()->create();
        foreach (['create', 'edit', 'list', 'view', 'publish', 'close', 'cancel', 'duplicate'] as $name) {
            $this->assertStringContainsString('Only TOGA Racing event managers', $this->run_($name, ['event' => (string) $event->id] + self::CREATE, self::DRIVER)->json('data.content'));
        }
        $this->assertStringContainsString('Only TOGA Racing event managers', $this->press(self::DRIVER, "race:publish:{$event->id}")->json('data.content'));
        $this->assertSame([], $this->suggest('', self::DRIVER));
        $this->assertSame([], $this->suggest('', '3000'));
        $this->assertTrue($event->fresh()->isDraft());
        $this->assertDatabaseCount('race_events', 1);
    }

    public function test_events_are_suggested_by_name(): void
    {
        $monza = RaceEvent::factory()->create(['name' => 'Monza 100']);
        RaceEvent::factory()->create();
        $this->assertSame(["#{$monza->id} Monza 100 (Draft)"], array_column($this->suggest('100', self::MANAGER), 'name'));
        $this->assertCount(2, $this->suggest('', self::MANAGER));
        $this->assertDatabaseCount('discord_interaction_receipts', 0);
    }

    public function test_the_definition_respects_discord_rules_and_registers_idempotently(): void
    {
        foreach (ManagerCommands::definition()['options'] as $subcommand) {
            $this->assertLessThanOrEqual(25, count($subcommand['options']));
            $seenOptional = false;
            foreach ($subcommand['options'] as $option) {
                $this->assertMatchesRegularExpression('/^[a-z-]{1,32}$/', $option['name']);
                $this->assertLessThanOrEqual(100, mb_strlen($option['description']));
                $this->assertFalse($seenOptional && ($option['required'] ?? false), 'Required options come first.');
                $seenOptional = $seenOptional || ! ($option['required'] ?? false);
            }
        }

        $this->artisan('race-events:register-command')->assertSuccessful();
        $this->assertCount(1, $this->discordCalls('POST', '#/applications/555/guilds/900/commands$#'));
        $this->discord = fn () => Http::response(['message' => 'Missing Access'], 403);
        $this->artisan('race-events:register-command')->assertFailed();
    }

    private function run_(string $subcommand, array $options = [], string $user = self::MANAGER): TestResponse
    {
        return $this->interact(['type' => 2, 'data' => ['name' => 'race-event', 'options' => [[
            'name' => $subcommand, 'type' => 1, 'options' => array_map(fn ($name, $value) => compact('name', 'value'), array_keys($options), $options),
        ]]]], $user)->assertOk();
    }

    private function suggest(string $typed, string $user): array
    {
        return $this->interact(['type' => 4, 'data' => ['name' => 'race-event', 'options' => [[
            'name' => 'view', 'options' => [['name' => 'event', 'value' => $typed, 'focused' => true]],
        ]]]], $user)->assertOk()->assertJsonPath('type', 8)->json('data.choices');
    }
}
