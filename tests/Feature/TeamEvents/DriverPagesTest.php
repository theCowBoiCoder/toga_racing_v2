<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;

class DriverPagesTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
    }

    public function test_answers_are_shared_between_the_website_and_discord(): void
    {
        [$first, $second] = $this->event->slots;
        $gt3 = $this->event->classes->first()->id;
        $this->respond([$first->id => ['status' => 'available', 'classes' => [$gt3]], $second->id => ['status' => '']])
            ->assertRedirect(route('team.events.show', $this->event))->assertSessionHasNoErrors();

        $this->assertSame(1, $this->event->responses()->count(), 'A date left blank is not a "no".');
        $this->assertCount(1, $this->discordCalls('PATCH', '#/messages/5000$#'));
        $panel = $this->press(self::DRIVER, "race:mine:{$this->event->id}:1", [], ['message' => ['id' => '5000']]);
        $this->assertStringContainsString('✅ Available · GT3', $panel->json('data.content'));

        $this->travel(1)->seconds();
        $this->press(self::DRIVER, "race:set:{$this->event->id}:1:{$first->id}:maybe");
        $page = $this->signedInAs(self::DRIVER)->get(route('team.events.show', $this->event))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="maybe" checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/value="available" checked/', $page);
        $this->signedInAs(self::DRIVER)->get(route('team.events'))->assertOk()->assertSee('1 of 2');
    }

    public function test_a_driver_can_only_write_their_own_answers_but_sees_who_else_can_race(): void
    {
        $slot = $this->event->slots->first();
        $this->signedInAs('2001')->post(route('team.events.respond', $this->event), ['poll_version' => 1, 'discord_user_id' => self::DRIVER, 'answers' => [$slot->id => ['status' => 'available', 'discord_user_id' => self::DRIVER]]]);
        $this->assertSame('2001', $this->event->responses()->sole()->discord_user_id);

        $this->signedInAs(self::DRIVER)->get(route('team.events.show', $this->event))->assertOk()->assertSee('✅ Available (1)')->assertSee('Member 2001')->assertDontSee('checked', false);
        $this->signedInAs(self::DRIVER)->get(route('team.events'))->assertOk()->assertDontSee('Member 2001')->assertDontSee('Manage');
    }

    public function test_picking_a_class_without_an_answer_is_explained_not_dropped(): void
    {
        [$first, $second] = $this->event->slots;
        $gt3 = $this->event->classes->first()->id;
        $this->respond([$first->id => ['status' => 'available'], $second->id => ['classes' => [$gt3]]])->assertSessionHasErrors('answers');
        $this->assertDatabaseCount('race_event_responses', 0);
    }

    public function test_discord_says_what_to_do_next(): void
    {
        $slot = $this->event->slots->first();
        $key = "{$this->event->id}:1";
        $step = fn (string $id, array $data = [], array $extra = []) => $this->press(self::DRIVER, $id, $data, $extra)->json('data.content');

        $this->assertStringContainsString('Choose a date below', $step("race:mine:{$key}", [], ['message' => ['id' => '5000']]));
        $this->assertStringContainsString('Press **Available** or **Maybe**', $step("race:show:{$key}", ['values' => [(string) $slot->id]]));
        $this->assertStringContainsString('Now pick every class', $step("race:set:{$key}:{$slot->id}:available"));
        $this->assertStringNotContainsString('👉', $step("race:classes:{$key}:{$slot->id}", ['values' => [(string) $this->event->classes->first()->id]]));
        $this->assertStringNotContainsString('👉', $step("race:set:{$key}:{$slot->id}:unavailable"));
    }

    public function test_saving_is_all_or_nothing(): void
    {
        $other = RaceEvent::factory()->open()->create();
        $this->respond([$this->event->slots->first()->id => ['status' => 'available'], $other->slots->first()->id => ['status' => 'available']])->assertSessionHasErrors('response');
        $this->respond([$this->event->slots->first()->id => ['status' => 'available', 'classes' => [$other->classes->first()->id]]])->assertSessionHasErrors('response');
        $this->respond([$this->event->slots->first()->id => ['status' => '']])->assertSessionHasErrors('answers');
        $this->respond([$this->event->slots->first()->id => ['status' => 'perhaps']])->assertSessionHasErrors();
        $this->assertDatabaseCount('race_event_responses', 0);
    }

    public function test_closed_expired_and_changed_polls_refuse_answers(): void
    {
        $answers = [$this->event->slots->first()->id => ['status' => 'available']];
        $this->event->update(['poll_version' => 2]);
        $this->respond($answers)->assertSessionHasErrors('response');
        $this->event->update(['poll_version' => 1, 'status' => RaceEventStatus::Closed]);
        $this->respond($answers)->assertSessionHasErrors('response');
        $this->signedInAs(self::DRIVER)->get(route('team.events.show', $this->event))->assertOk()->assertSee('Responses are closed')->assertDontSee('Save my availability');

        $this->event->update(['status' => RaceEventStatus::Open]);
        $this->travelTo($this->event->response_deadline_at);
        $this->respond($answers)->assertSessionHasErrors('response');
        $this->signedInAs(self::DRIVER)->get(route('team.events.show', $this->event))->assertOk()->assertSee('Responses are closed');
    }

    public function test_pages_are_private_to_the_right_people(): void
    {
        $url = route('team.events.show', $this->event);
        $this->get($url)->assertRedirect(route('team.sign-in'));
        $this->signedInAs('3000')->get($url)->assertForbidden();
        $this->signedInAs(self::DRIVER)->get(route('team.events.show', RaceEvent::factory()->create()))->assertNotFound();

        $this->event->update(['audience_role_id' => self::ENDURANCE_ROLE]);
        $this->signedInAs(self::DRIVER)->get($url)->assertForbidden();
        $this->signedInAs(self::DRIVER)->get(route('team.events'))->assertOk()->assertDontSee('6 Hours of Spa');
        $this->signedInAs('2001')->get($url)->assertOk();
        $this->signedInAs(self::MANAGER)->get($url)->assertOk()->assertSee('as a manager')->assertDontSee('Save my availability');
        $this->respond([$this->event->slots->first()->id => ['status' => 'available']], self::MANAGER)->assertForbidden();

        $this->members['2001'] = [];
        $this->signedInAs('2001')->get($url)->assertForbidden();
        $this->respond([$this->event->slots->first()->id => ['status' => Availability::Available->value]], '2001')->assertForbidden();
    }

    private function respond(array $answers, string $user = self::DRIVER)
    {
        return $this->signedInAs($user)->post(route('team.events.respond', $this->event), ['poll_version' => 1, 'answers' => $answers]);
    }
}
