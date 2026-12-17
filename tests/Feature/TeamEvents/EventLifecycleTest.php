<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventNotice;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\RaceEventData;
use App\Services\TeamEvents\RaceEvents;
use App\Services\TeamEvents\Responses;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

class EventLifecycleTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
    }

    public function test_moving_a_date_keeps_other_answers_and_asks_affected_drivers_again(): void
    {
        [$first, $second] = $this->event->slots;
        $this->answer('2000', $first->id);
        $this->answer('2000', $second->id);
        $this->answer('2001', $second->id);

        $this->edit(function (array $input) {
            $input['slots'][0]['at'] = '2026-10-08 20:00';

            return $input;
        })->assertSessionHasNoErrors();

        $event = $this->event->fresh();
        $this->assertSame(2, $event->poll_version);
        $this->assertSame(['2000', '2001'], $event->responses()->valid()->orderBy('discord_user_id')->pluck('discord_user_id')->all());
        $this->assertSame([$second->id], $event->responses()->valid()->distinct()->pluck('race_event_slot_id')->all());
        $notice = RaceEventNotice::sole();
        $this->assertSame(['changed', '2000', 'sent'], [$notice->kind, $notice->discord_user_id, $notice->state]);

        $stale = $this->press('2000', "race:set:{$event->id}:1:{$second->id}:unavailable");
        $this->assertStringContainsString('has changed', $stale->json('data.content'));
    }

    public function test_restoring_a_removed_date_does_not_revive_its_old_answers(): void
    {
        $original = RaceEventData::toInput($this->event);
        $this->answer('2000', $this->event->slots->first()->id);
        $this->edit(fn (array $input) => ['slots' => [$input['slots'][1]]] + $input);
        $this->edit(fn () => $original);

        $this->assertCount(2, $this->event->fresh()->slots);
        $this->assertSame(0, $this->event->responses()->valid()->count());
    }

    public function test_removing_a_class_only_affects_drivers_who_picked_it(): void
    {
        $slot = $this->event->slots->first();
        [$gt3, $lmp2] = $this->event->classes->modelKeys();
        $this->answer('2000', $slot->id, [$gt3]);
        $this->answer('2001', $slot->id, [$gt3, $lmp2]);
        $this->edit(fn (array $input) => ['classes' => ['GT3']] + $input)->assertSessionHasNoErrors();

        $this->assertSame(['2000'], $this->event->responses()->valid()->pluck('discord_user_id')->all());
        $this->assertSame(['2001'], RaceEventNotice::pluck('discord_user_id')->all());
    }

    public function test_changing_the_race_itself_affects_everyone_but_a_rename_affects_nobody(): void
    {
        $this->answer('2000', $this->event->slots->first()->id);
        $this->edit(fn (array $input) => ['name' => 'Renamed', 'required_drivers' => 4] + $input)->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [$this->event->responses()->valid()->count(), $this->event->fresh()->poll_version]);

        $this->edit(fn (array $input) => ['track' => 'Monza'] + $input)->assertSessionHasNoErrors();
        $this->assertSame([0, 2], [$this->event->responses()->valid()->count(), $this->event->fresh()->poll_version]);
    }

    public function test_an_open_poll_refuses_changes_that_cannot_be_honoured(): void
    {
        $this->edit(fn (array $input) => ['audience_role_id' => self::ENDURANCE_ROLE] + $input)->assertSessionHasErrors('event');
        $this->edit(fn (array $input) => ['response_deadline' => '2026-09-30 10:00'] + $input)->assertSessionHasErrors('event');
        $this->edit(fn (array $input) => ['slots' => [['at' => '2026-09-30 10:00'], ...$input['slots']], 'response_deadline' => null] + $input)->assertSessionHasErrors('event');
        $this->assertCount(2, $this->event->fresh()->slots);
        $this->assertNotNull($this->event->fresh()->response_deadline_at);
    }

    public function test_closing_and_cancelling_stop_votes_and_remove_the_controls(): void
    {
        Queue::fake();
        $slot = $this->event->slots->first();
        $this->signedInAs(self::MANAGER)->post(route('team.manage.close', $this->event))->assertSessionHasNoErrors();
        $this->assertStringContainsString('closed', $this->press('2000', "race:set:{$this->event->id}:1:{$slot->id}:available")->json('data.content'), 'Votes stop before Discord is updated.');
        $this->assertSame([], app(PollMessage::class)->components($this->event->fresh()));
        $this->assertStringContainsString('Closed', app(PollMessage::class)->embed($this->event->fresh())['title']);

        $this->signedInAs(self::MANAGER)->post(route('team.manage.cancel', $this->event))->assertSessionHasNoErrors();
        $this->signedInAs(self::MANAGER)->post(route('team.manage.cancel', $this->event))->assertSessionHasErrors('event');
        $this->assertSame(['closed', 'cancelled'], $this->event->audits()->reorder('id')->pluck('action')->all());
        $this->assertSame('1000', $this->event->audits()->first()->actor_discord_id);
    }

    public function test_cancelling_tells_drivers_who_expected_to_race(): void
    {
        $slot = $this->event->slots->first();
        $this->answer('2000', $slot->id);
        $this->answer('2001', $slot->id, status: Availability::Unavailable);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.cancel', $this->event));

        $this->assertSame(['2000'], RaceEventNotice::where('kind', 'cancelled')->pluck('discord_user_id')->all());
        $this->assertCount(1, $this->discordCalls('POST', '#/users/@me/channels$#'));
    }

    public function test_a_driver_with_closed_direct_messages_is_mentioned_alone_in_the_channel(): void
    {
        $this->discord = fn ($request) => str_contains($request->url(), 'users/@me/channels') ? Http::response(['message' => 'Cannot send messages to this user'], 403) : null;
        $this->answer('2000', $this->event->slots->first()->id);
        $this->edit(fn (array $input) => ['track' => 'Monza'] + $input);

        $message = $this->discordCalls('POST', '#/channels/600/messages$#')[0];
        $this->assertStringStartsWith('<@2000> ', $message['content']);
        $this->assertSame(['parse' => [], 'users' => ['2000']], $message['allowed_mentions']);
        $this->assertSame('sent', RaceEventNotice::sole()->state);
    }

    public function test_the_scheduler_closes_polls_at_their_deadline_or_last_date(): void
    {
        $noDeadline = RaceEvent::factory()->open()->create(['response_deadline_at' => null]);
        $this->travelTo($this->event->response_deadline_at->subSecond());
        $this->artisan('race-events:close-expired')->assertSuccessful();
        $this->assertTrue($this->event->fresh()->isOpen());

        $this->travel(1)->seconds();
        $this->artisan('race-events:close-expired');
        $this->assertSame([RaceEventStatus::Closed, RaceEventStatus::Open], [$this->event->fresh()->status, $noDeadline->fresh()->status]);
        $this->assertSame('Scheduler', $this->event->audits()->sole()->actor_name);

        $this->travelTo($noDeadline->slots->last()->starts_at);
        $this->artisan('race-events:close-expired');
        $this->assertSame(RaceEventStatus::Closed, $noDeadline->fresh()->status);
    }

    public function test_a_duplicate_is_a_clean_draft(): void
    {
        $this->answer('2000', $this->event->slots->first()->id);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.duplicate', $this->event));
        $copy = RaceEvent::latest('id')->first();

        $this->assertNotSame($this->event->id, $copy->id);
        $this->assertTrue($copy->isDraft());
        $this->assertNull($copy->discord_message_id);
        $this->assertNull($copy->publish_state);
        $this->assertSame(0, $copy->responses()->count());
        $this->assertSame(RaceEventData::toInput($this->event), RaceEventData::toInput($copy));
    }

    public function test_a_failed_message_update_can_be_tried_again(): void
    {
        $this->event->update(['content_version' => 3, 'synced_version' => 2, 'sync_error' => 'Unknown Channel']);
        $this->artisan('race-events:sync-messages');
        $this->assertSame([], $this->discordCalls('PATCH', '#messages/5000#'), 'A permanent failure waits for a manager.');

        $this->signedInAs(self::MANAGER)->post(route('team.manage.sync', $this->event))->assertSessionHasNoErrors();
        $this->assertSame([4, null], [$this->event->fresh()->synced_version, $this->event->fresh()->sync_error]);

        $this->event->update(['content_version' => 9]);
        $this->travel(10)->minutes();
        $this->artisan('race-events:sync-messages');
        $this->assertSame(9, $this->event->fresh()->synced_version);
    }

    public function test_drivers_cannot_use_lifecycle_controls(): void
    {
        foreach (['close', 'cancel', 'duplicate', 'sync'] as $action) {
            $this->signedInAs(self::DRIVER)->post(route("team.manage.{$action}", $this->event))->assertForbidden();
        }
        $this->assertTrue($this->event->fresh()->isOpen());
    }

    public function test_a_closed_poll_cannot_be_edited(): void
    {
        app(RaceEvents::class)->close($this->event, new Actor('1000', 'Manager'));
        $this->assertThrows(fn () => app(RaceEvents::class)->update($this->event, RaceEventData::fromInput(RaceEventData::toInput($this->event)), new Actor('1000', 'Manager')), ValidationException::class);
    }

    private function edit(callable $change)
    {
        $input = $change(RaceEventData::toInput($this->event->fresh()));

        return $this->signedInAs(self::MANAGER)->put(route('team.manage.update', $this->event), ['class_list' => implode(',', $input['classes'])] + $input);
    }

    private function answer(string $driver, int $slotId, ?array $classes = null, Availability $status = Availability::Available): void
    {
        app(Responses::class)->record($this->event->id, $slotId, new Actor($driver, "Member {$driver}"), $status, $classes, $this->event->fresh()->poll_version);
    }
}
