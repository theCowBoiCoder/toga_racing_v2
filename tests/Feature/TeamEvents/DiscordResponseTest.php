<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventResponse;
use Illuminate\Testing\TestResponse;

class DiscordResponseTest extends TeamEventsTestCase
{
    private const POLL = ['message' => ['id' => '5000']];

    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
    }

    public function test_a_driver_answers_each_date_and_picks_classes_privately(): void
    {
        [$first, $second] = $this->event->slots;

        $opened = $this->press(self::DRIVER, $this->control('slot'), ['values' => [(string) $first->id]], self::POLL);
        $opened->assertJsonPath('type', 4)->assertJsonPath('data.flags', 64);
        $this->assertStringContainsString('No response yet', $opened->json('data.content'));
        $this->assertCount(2, $opened->json('data.components'), 'Classes are only offered once the driver says they can race.');

        $saved = $this->press(self::DRIVER, $this->control('set', $first->id, 'available'));
        $saved->assertJsonPath('type', 7);
        $this->assertStringContainsString('✅ Available', $saved->json('data.content'));
        $this->assertStringContainsString('No response yet', $saved->json('data.content'));
        $this->assertCount(3, $saved->json('data.components'));

        $this->travel(1)->seconds();
        $classes = $this->event->classes->modelKeys();
        $chosen = $this->press(self::DRIVER, $this->control('classes', $first->id), ['values' => array_map(strval(...), $classes)]);
        $this->assertStringContainsString('✅ Available · GT3, LMP2', $chosen->json('data.content'));
        $this->assertTrue($chosen->json('data.components.2.components.0.options.0.default'));

        $this->press(self::DRIVER, $this->control('set', $second->id, 'unavailable'));
        $this->assertSame(
            [$first->id => Availability::Available, $second->id => Availability::Unavailable],
            RaceEventResponse::where('discord_user_id', self::DRIVER)->get()->mapWithKeys(fn ($response) => [$response->race_event_slot_id => $response->status])->all(),
        );
        $this->assertStringNotContainsString('Member 2000', $this->press('2001', $this->control('mine'), [], self::POLL)->json('data.content'));
    }

    public function test_a_single_date_poll_is_answered_straight_from_the_message(): void
    {
        $this->event->slots->last()->delete();
        $slot = $this->event->slots->first();
        $reply = $this->press(self::DRIVER, $this->control('answer', $slot->id, 'maybe'), [], self::POLL);

        $reply->assertJsonPath('type', 4)->assertJsonPath('data.flags', 64);
        $this->assertSame(Availability::Maybe, $slot->responses()->sole()->status);
        $this->assertCount(2, $reply->json('data.components'));
    }

    public function test_choosing_a_class_never_counts_as_an_answer(): void
    {
        $slot = $this->event->slots->first();
        $this->assertRefused($this->press(self::DRIVER, $this->control('classes', $slot->id), ['values' => [(string) $this->event->classes->first()->id]]), 'Available or Maybe first');
    }

    public function test_responses_are_refused_for_the_wrong_person_place_or_time(): void
    {
        $slot = $this->event->slots->first();
        $set = $this->control('set', $slot->id, 'available');
        $other = RaceEvent::factory()->open()->create(['discord_message_id' => '5001']);

        $this->assertRefused($this->press(self::MANAGER, $set), 'different team role');
        $this->assertRefused($this->press(self::DRIVER, $set, [], ['channel_id' => '601']), 'no longer available');
        $this->assertRefused($this->press(self::DRIVER, $this->control('answer', $slot->id, 'available'), [], ['message' => ['id' => '5999']]), 'no longer available');
        $this->assertRefused($this->press(self::DRIVER, $this->control('set', $other->slots->first()->id, 'available')), 'not part of this event');
        $this->assertRefused($this->press(self::DRIVER, $this->control('set', $slot->id, 'perhaps')), 'Choose Available');
        $this->assertRefused($this->press(self::DRIVER, "race:set:{$this->event->id}:7:{$slot->id}:available"), 'has changed');
        $this->assertRefused($this->press(self::DRIVER, 'race:set:999:1:1:available'), 'no longer available');

        $this->event->update(['audience_role_id' => self::ENDURANCE_ROLE]);
        $this->assertRefused($this->press(self::DRIVER, $set), 'different team role');
        $this->event->update(['audience_role_id' => null, 'status' => RaceEventStatus::Closed]);
        $this->assertRefused($this->press(self::DRIVER, $set), 'closed');
        $this->event->update(['status' => RaceEventStatus::Open]);
        $this->travelTo($this->event->response_deadline_at);
        $this->assertRefused($this->press(self::DRIVER, $set), 'closed');
    }

    public function test_a_class_from_another_event_is_refused(): void
    {
        $slot = $this->event->slots->first();
        $this->press(self::DRIVER, $this->control('set', $slot->id, 'available'));
        $foreign = RaceEvent::factory()->create()->classes->first();
        $reply = $this->press(self::DRIVER, $this->control('classes', $slot->id), ['values' => [(string) $foreign->id]]);

        $this->assertStringContainsString('belong to this event', $reply->json('data.content'));
        $this->assertCount(0, $slot->responses()->sole()->classes);
    }

    public function test_late_and_repeated_deliveries_do_not_overwrite_newer_answers(): void
    {
        $slot = $this->event->slots->first();
        $early = (string) ((((int) now()->getTimestampMs() - 1420070400000) << 22) + 1);
        $this->travel(5)->seconds();
        $this->press(self::DRIVER, $this->control('set', $slot->id, 'available'));

        $late = $this->press(self::DRIVER, $this->control('set', $slot->id, 'unavailable'), [], ['id' => $early]);
        $this->assertStringContainsString('newer response was already saved', $late->json('data.content'));
        $this->assertStringContainsString('already been received', $this->press(self::DRIVER, $this->control('set', $slot->id, 'unavailable'), [], ['id' => $early])->json('data.content'));
        $this->assertSame(Availability::Available, $slot->responses()->sole()->status);
    }

    private function control(string $action, int|string ...$rest): string
    {
        return implode(':', ['race', $action, $this->event->id, 1, ...$rest]);
    }

    private function assertRefused(TestResponse $response, string $message): void
    {
        $response->assertOk()->assertJsonPath('type', 4)->assertJsonPath('data.flags', 64);
        $this->assertStringContainsString($message, $response->json('data.content'));
        $this->assertDatabaseCount('race_event_responses', 0);
    }
}
