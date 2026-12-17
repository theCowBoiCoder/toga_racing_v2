<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\PublishState;
use App\Enums\RaceEventStatus;
use App\Jobs\PublishRaceEvent;
use App\Models\RaceEvent;
use App\Services\TeamEvents\AvailabilitySummary;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\PollPublisher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class PublishPollTest extends TeamEventsTestCase
{
    private const MESSAGES = '#/channels/600/messages$#';

    public function test_publishing_posts_once_and_opens_the_poll(): void
    {
        $event = RaceEvent::factory()->create(['audience_role_id' => self::ENDURANCE_ROLE]);
        $this->publish($event)->assertRedirect(route('team.manage.show', $event))->assertSessionHasNoErrors();

        $event->refresh();
        $this->assertSame([RaceEventStatus::Open, PublishState::Published, '5000', self::GUILD], [$event->status, $event->publish_state, $event->discord_message_id, $event->discord_guild_id]);

        $this->publish($event)->assertSessionHasErrors('event');
        $calls = $this->discordCalls('POST', self::MESSAGES);
        $this->assertCount(1, $calls);
        $this->assertSame('<@&801>', $calls[0]['content']);
        $this->assertSame(['parse' => [], 'roles' => ['801']], $calls[0]['allowed_mentions']);
        $this->assertTrue($calls[0]['enforce_nonce']);
        $slot = $event->slots->first();
        $this->assertStringContainsString("<t:{$slot->starts_at->timestamp}:F>", $calls[0]['embeds'][0]['fields'][0]['value']);
        $this->assertSame("race:slot:{$event->id}:1", $calls[0]['components'][0]['components'][0]['custom_id']);
        $this->assertSame((string) $slot->id, $calls[0]['components'][0]['components'][0]['options'][0]['value']);
    }

    public function test_a_single_slot_poll_has_direct_answer_buttons_and_mentions_all_driver_roles(): void
    {
        $event = RaceEvent::factory()->create();
        $event->slots->last()->delete();
        $payload = app(PollMessage::class)->toPublish($event->fresh());

        $this->assertSame('<@&800> <@&801>', $payload['content']);
        $this->assertSame(['Available', 'Maybe', 'Unavailable'], array_column($payload['components'][0]['components'], 'label'));
    }

    public function test_the_largest_allowed_event_fits_within_discord_limits(): void
    {
        $event = RaceEvent::factory()->create(['name' => str_repeat('*', 180), 'track' => str_repeat('[', 160)]);
        for ($index = 0; $index < 8; $index++) {
            $event->slots()->create(['starts_at' => now()->addDays(20 + $index)]);
            $event->classes()->create(['name' => $index.str_repeat('_', 59)]);
        }
        $payload = app(PollMessage::class)->toPublish($event->fresh());
        $embed = app(PollMessage::class)->embed($event->fresh(), AvailabilitySummary::for($event->fresh()));

        $this->assertLessThanOrEqual(256, mb_strlen($embed['title']));
        $this->assertLessThanOrEqual(25, count($embed['fields']));
        foreach ($embed['fields'] as $field) {
            $this->assertLessThanOrEqual(1024, mb_strlen($field['value']));
        }
        $this->assertLessThanOrEqual(6000, mb_strlen($embed['title'].$embed['description'].$embed['footer']['text'].collect($embed['fields'])->map(fn ($field) => $field['name'].$field['value'])->implode('')));
        $this->assertCount(10, $payload['components'][0]['components'][0]['options']);
        $this->assertLessThanOrEqual(5, count($payload['components']));
    }

    public function test_a_definite_failure_can_be_retried(): void
    {
        $this->discord = fn ($request) => str_contains($request->url(), '/messages') ? Http::response(['message' => 'Missing Access'], 403) : null;
        $event = RaceEvent::factory()->create();
        $this->publish($event);
        $this->assertSame([PublishState::Failed, RaceEventStatus::Draft], [$event->fresh()->publish_state, $event->fresh()->status]);
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $event))->assertOk()->assertSee('Missing Access');

        $this->discord = null;
        $this->publish($event);
        $this->assertSame(RaceEventStatus::Open, $event->fresh()->status);
    }

    public function test_a_lost_reply_is_never_retried_automatically(): void
    {
        foreach ([fn () => Http::response([], 502), fn () => throw new ConnectionException('timeout')] as $failure) {
            $this->discord = fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/messages') ? $failure() : null;
            $event = RaceEvent::factory()->create();
            $this->publish($event);
            $this->assertSame(PublishState::Uncertain, $event->fresh()->publish_state);
            $this->publish($event)->assertSessionHasErrors('event');
            $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $event))->assertOk()->assertSee('may already be in the channel');
            $this->signedInAs(self::MANAGER)->get(route('team.manage.edit', $event))->assertRedirect(route('team.manage.show', $event));
        }
    }

    public function test_a_manager_can_link_the_message_that_was_posted(): void
    {
        $event = RaceEvent::factory()->create(['publish_state' => PublishState::Uncertain]);
        $link = 'https://discord.com/channels/900/600/123456789012345678';
        $this->discord = fn ($request) => str_contains($request->url(), '/messages/') ? Http::response(['author' => ['id' => '555'], 'embeds' => [['footer' => ['text' => 'another event']]]]) : null;
        $this->signedInAs(self::MANAGER)->post(route('team.manage.publish.posted', $event), ['message' => $link])->assertSessionHasErrors('event');

        $this->discord = fn ($request) => str_contains($request->url(), '/messages/') ? Http::response(['author' => ['id' => '555'], 'embeds' => [['footer' => ['text' => PollMessage::footer($event)]]]]) : null;
        $this->signedInAs(self::MANAGER)->post(route('team.manage.publish.posted', $event), ['message' => $link])->assertSessionHasNoErrors();
        $this->assertSame(['123456789012345678', RaceEventStatus::Open], [$event->fresh()->discord_message_id, $event->fresh()->status]);
    }

    public function test_a_manager_can_confirm_nothing_was_posted(): void
    {
        $event = RaceEvent::factory()->create(['publish_state' => PublishState::Uncertain]);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.publish.not-posted', $event))->assertSessionHasNoErrors();
        $this->assertSame(PublishState::Failed, $event->fresh()->publish_state);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.publish.not-posted', $event))->assertSessionHasErrors('event');
    }

    public function test_rate_limiting_waits_and_then_publishes(): void
    {
        $event = RaceEvent::factory()->create(['publish_state' => PublishState::Queued]);
        $this->discord = fn () => Http::response(['retry_after' => 2.4], 429);
        $job = (new PublishRaceEvent($event->id))->withFakeQueueInteractions();
        $job->handle(app(PollPublisher::class));
        $job->assertReleased(delay: 3);
        $this->assertSame(PublishState::Queued, $event->fresh()->publish_state);

        $this->discord = null;
        $job->handle(app(PollPublisher::class));
        $this->assertSame(PublishState::Published, $event->fresh()->publish_state);
    }

    public function test_an_interrupted_worker_leaves_the_event_uncertain(): void
    {
        $event = RaceEvent::factory()->create(['publish_state' => PublishState::Sending]);
        app(PollPublisher::class)->send($event->id);
        $this->assertSame(PublishState::Uncertain, $event->fresh()->publish_state);
        $this->assertSame([], $this->discordCalls('POST', self::MESSAGES));
    }

    public function test_publishing_is_refused_when_switched_off_or_the_event_is_out_of_date(): void
    {
        Queue::fake();
        $event = RaceEvent::factory()->create(['response_deadline_at' => now()->subMinute()]);
        $this->publish($event)->assertSessionHasErrors('event');
        config()->set('team_events.publishing_enabled', false);
        $this->publish(RaceEvent::factory()->create())->assertSessionHasErrors('event');
        Queue::assertNothingPushed();
    }

    public function test_publishing_uses_its_own_queue(): void
    {
        Queue::fake();
        $this->publish(RaceEvent::factory()->create());
        Queue::assertPushedOn('discord', PublishRaceEvent::class);
    }

    private function publish(RaceEvent $event)
    {
        return $this->signedInAs(self::MANAGER)->post(route('team.manage.publish', $event));
    }
}
