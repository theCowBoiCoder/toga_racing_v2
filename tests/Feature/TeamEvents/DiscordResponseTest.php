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
        $this->assertCount(3, $opened->json('data.components'));

        $saved = $this->press(self::DRIVER, $this->control('set', $first->id, 'available'));
        $saved->assertJsonPath('type', 7);
        $this->assertStringContainsString('✅ Available', $saved->json('data.content'));
        $this->assertStringContainsString('No response yet', $saved->json('data.content'));
        $this->assertCount(3, $saved->json('data.components'));

        $this->travel(1)->seconds();
        [$gt3, $lmp2] = $this->event->classes->modelKeys();
        $this->press(self::DRIVER, $this->control('class', $first->id, $gt3, 'on'));
        $chosen = $this->press(self::DRIVER, $this->control('class', $first->id, $lmp2, 'on'));
        $this->assertStringContainsString('✅ Available · GT3, LMP2', $chosen->json('data.content'));
        $this->assertSame(['✓ GT3', '✓ LMP2'], $chosen->json('data.components.2.components.*.label'));

        $removed = $this->press(self::DRIVER, $chosen->json('data.components.2.components.0.custom_id'));
        $this->assertStringContainsString('✅ Available · LMP2', $removed->json('data.content'));
        $this->assertSame(['GT3', '✓ LMP2'], $removed->json('data.components.2.components.*.label'));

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
        $this->press(self::DRIVER, $this->control('class', $slot->id, $this->event->classes->first()->id, 'on'));
        $this->assertSame(Availability::Maybe, $slot->responses()->sole()->status, 'Picking a class keeps a Maybe.');
        $this->assertCount(2, $reply->json('data.components'));
    }

    public function test_tapping_a_class_answers_available(): void
    {
        $slot = $this->event->slots->first();
        [$gt3, $lmp2] = $this->event->classes->modelKeys();
        $this->assertRefused($this->press(self::DRIVER, $this->control('class', $slot->id, $gt3, 'off')), 'Available or Maybe first');

        $this->assertStringContainsString('✅ Available · GT3', $this->press(self::DRIVER, $this->control('class', $slot->id, $gt3, 'on'))->json('data.content'));
        $this->press(self::DRIVER, $this->control('class', $slot->id, $gt3, 'on'));
        $this->assertCount(1, $slot->responses()->sole()->classes, 'The same tap twice changes nothing.');

        $this->press(self::DRIVER, $this->control('set', $slot->id, 'unavailable'));
        $this->press(self::DRIVER, $this->control('class', $slot->id, $lmp2, 'on'));
        $this->assertSame([Availability::Available, [$lmp2]], [$slot->responses()->sole()->status, $slot->responses()->sole()->classes->modelKeys()]);
    }

    public function test_the_most_classes_allowed_still_fit_in_one_reply(): void
    {
        foreach (range(3, 10) as $number) {
            $this->event->classes()->create(['name' => str_repeat('C', 58).$number]);
        }
        $rows = $this->press(self::DRIVER, $this->control('set', $this->event->slots->first()->id, 'available'))->json('data.components');
        $this->assertLessThanOrEqual(5, count($rows));
        $this->assertSame([1, 3, 5, 5], array_map(fn (array $row) => count($row['components']), $rows));
        $this->assertLessThanOrEqual(80, max(array_map(mb_strlen(...), array_column($rows[3]['components'], 'label'))));
        $this->assertLessThanOrEqual(100, max(array_map(strlen(...), array_column($rows[3]['components'], 'custom_id'))));
    }

    public function test_the_menu_in_older_replies_still_saves(): void
    {
        $slot = $this->event->slots->first();
        $this->press(self::DRIVER, $this->control('set', $slot->id, 'available'));
        $this->press(self::DRIVER, $this->control('classes', $slot->id), ['values' => array_map(strval(...), $this->event->classes->modelKeys())]);
        $this->assertCount(2, $slot->responses()->sole()->classes);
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
        $reply = $this->press(self::DRIVER, $this->control('class', $slot->id, $foreign->id, 'on'));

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
