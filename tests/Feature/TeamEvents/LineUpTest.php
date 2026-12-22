<?php

namespace Tests\Feature\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventNotice;
use App\Models\RaceEventSelection;
use App\Services\TeamEvents\Actor;
use App\Services\TeamEvents\LineUps;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\Responses;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Http;

class LineUpTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = RaceEvent::factory()->open()->create(['discord_message_id' => '5000']);
        $slot = $this->event->slots->first()->id;
        app(Responses::class)->record($this->event->id, $slot, new Actor('2000', 'Member 2000'), Availability::Available, null, 1);
        app(Responses::class)->record($this->event->id, $slot, new Actor('2001', 'Member 2001'), Availability::Unavailable, null, 1);
        $this->members['2002'] = [self::DRIVER_ROLE];
    }

    public function test_votes_never_confirm_an_event_but_a_manager_can(): void
    {
        $this->assertNull($this->event->fresh()->confirmed_slot_id);
        $this->confirm()->assertSessionHasNoErrors();

        $event = $this->event->fresh();
        $this->assertSame([RaceEventStatus::Closed, $event->slots->first()->id], [$event->status, $event->confirmed_slot_id]);
        $embed = app(PollMessage::class)->embed($event);
        $this->assertStringContainsString('Confirmed', $embed['title']);
        $this->assertSame('Confirmed date', $embed['fields'][0]['name']);
        $this->assertStringNotContainsString('Member', json_encode($embed));
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $event))->assertOk()->assertSee('No teams yet')->assertSee('Member 2002');
    }

    public function test_a_manager_allocates_drivers_and_reserves_and_tells_only_those_who_changed(): void
    {
        $entry = $this->confirmedWithCar();
        $this->save(['2000' => ["driver:{$entry}"], '2001' => ["reserve:{$entry}", 'Agreed by phone'], '2002' => ['']])
            ->assertSessionHasNoErrors()->assertSessionHas('team_status', 'Line-up saved. Telling 2 drivers privately.');
        $this->assertSame(['2000' => 'driver', '2001' => 'reserve'], $this->event->selections()->active()->pluck('role', 'discord_user_id')->all());
        $this->assertSame('Agreed by phone', $this->event->selections()->where('discord_user_id', '2001')->value('override_reason'));
        $this->assertStringContainsString('Car 1 (GT3', RaceEventNotice::where('discord_user_id', '2000')->sole()->body);

        $this->save(['2000' => ["driver:{$entry}"], '2001' => ['']], version: 2)->assertSessionHas('team_status', 'Line-up saved. Telling 1 driver privately.');
        $this->assertNotNull(RaceEventSelection::where('discord_user_id', '2001')->sole()->removed_at, 'History is kept.');
        $this->save(['2000' => ["driver:{$entry}"]], version: 3)->assertSessionHas('team_status', 'Nothing in the line-up changed.');
        $this->assertSame(3, RaceEventNotice::where('kind', 'selection')->count());
        $this->assertStringContainsString('Agreed by phone', json_encode($this->event->audits()->where('action', 'line_up_changed')->get()));
    }

    public function test_anyone_not_available_needs_a_reason(): void
    {
        $entry = $this->confirmedWithCar();
        foreach (['2001' => 'said they are unavailable', '2002' => 'has not answered'] as $driver => $message) {
            $this->save([$driver => ["driver:{$entry}"]])->assertSessionHasErrors(['line_up' => "Member {$driver} {$message} for this date. Give a reason to select them anyway."]);
        }
        $this->assertDatabaseCount('race_event_selections', 0);
    }

    public function test_invalid_outdated_and_ineligible_choices_change_nothing(): void
    {
        $this->save(['2000' => ['reserve']])->assertSessionHasErrors('line_up');
        $entry = $this->confirmedWithCar();
        $this->save(['2000' => ["driver:{$entry}"], '3000' => ["driver:{$entry}", 'x']])->assertSessionHasErrors('line_up');
        $this->save(['2000' => ['driver:999']])->assertSessionHasErrors('line_up');
        $this->save(['2000' => ['driver']])->assertSessionHasErrors('line_up');
        $this->save(['2000' => ["driver:{$entry}"]], version: 9)->assertSessionHasErrors('line_up');
        $this->discord = fn ($request) => str_contains($request->url(), 'members?') ? Http::response([], 500) : null;
        $this->save(['2000' => ["driver:{$entry}"]])->assertSessionHasErrors('line_up');
        $this->assertDatabaseCount('race_event_selections', 0);
        $this->assertDatabaseCount('race_event_notices', 0);
    }

    public function test_the_database_allows_one_place_per_driver(): void
    {
        $row = ['discord_user_id' => '2000', 'discord_name' => 'x', 'role' => 'reserve'];
        $this->event->selections()->create($row);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->event->selections()->create($row);
    }

    public function test_the_line_up_is_private_to_its_drivers_and_managers(): void
    {
        $entry = $this->confirmedWithCar();
        $this->save(['2000' => ["driver:{$entry}"]]);
        $url = route('team.events.show', $this->event);

        $this->signedInAs('2000')->get($url)->assertOk()->assertSee('You are in the line-up')->assertSee('Confirm my place');
        $this->signedInAs('2002')->get($url)->assertOk()->assertDontSee('line-up')->assertDontSee('Driver in');
        $this->signedInAs('2000')->put(route('team.manage.line-up', $this->event), [])->assertForbidden();
        $this->discord = fn ($request) => str_contains($request->url(), 'users/@me/channels') ? Http::response(['message' => 'No DMs'], 403) : null;
        $this->save(['2000' => ['']], version: 2);
        $this->assertSame('failed', RaceEventNotice::latest('id')->first()->state, 'A private notice is never posted in the channel instead.');
    }

    public function test_a_selected_driver_can_confirm_or_withdraw(): void
    {
        $entry = $this->confirmedWithCar();
        $this->save(['2000' => ["driver:{$entry}"]]);
        $place = route('team.events.place', $this->event);

        $this->signedInAs('2002')->post($place, ['answer' => 'accept'])->assertSessionHasErrors('line_up');
        $this->signedInAs('2000')->post($place, ['answer' => 'accept'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->event->selections()->sole()->acknowledged_at);
        $this->signedInAs('2000')->post($place, ['answer' => 'withdraw'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->event->selections()->active()->count());
        $this->assertSame(self::MANAGER, RaceEventNotice::where('kind', 'withdrawal')->sole()->discord_user_id);
        $this->save(['2000' => ["driver:{$entry}"]], version: 2)->assertSessionHasErrors('line_up');
        $this->save(['2000' => ["driver:{$entry}"]], version: 3)->assertSessionHasNoErrors();
        $this->assertNull($this->event->selections()->sole()->acknowledged_at);
    }

    public function test_dates_and_cars_in_use_are_protected(): void
    {
        $entry = $this->confirmedWithCar();
        $this->save(['2000' => ["driver:{$entry}"]]);
        $this->confirm($this->event->slots->last()->id)->assertSessionHasErrors('line_up');
        $remove = route('team.manage.entries.destroy', [$this->event, $entry]);
        $this->signedInAs(self::MANAGER)->delete($remove)->assertSessionHasErrors('line_up');
        $this->save(['2000' => ['']], version: 2);
        $this->signedInAs(self::MANAGER)->delete($remove)->assertSessionHasNoErrors();
        $this->confirm($this->event->slots->last()->id)->assertSessionHasNoErrors();

        $this->travelTo($this->event->slots->last()->starts_at);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.entries.store', $this->event), ['entry_name' => 'Late', 'entry_number' => '9', 'entry_car' => 'Any', 'line_up_version' => 3, 'entry_class_id' => $this->event->classes->first()->id])->assertSessionHasErrors('line_up');
    }

    public function test_cancelling_tells_selected_drivers_whatever_they_answered(): void
    {
        $entry = $this->confirmedWithCar();
        $this->save(['2001' => ["driver:{$entry}", 'Agreed']]);
        $this->signedInAs(self::MANAGER)->post(route('team.manage.cancel', $this->event));
        $this->assertSame(['2000', '2001'], RaceEventNotice::where('kind', 'cancelled')->orderBy('discord_user_id')->pluck('discord_user_id')->all());
    }

    private function confirm(?int $slotId = null)
    {
        return $this->signedInAs(self::MANAGER)->post(route('team.manage.confirm', $this->event), ['slot_id' => $slotId ?? $this->event->slots->first()->id]);
    }

    private function confirmedWithCar(): int
    {
        $this->confirm()->assertSessionHasNoErrors();
        app(LineUps::class)->addEntry($this->event, 'Car 1', $this->event->classes->first()->id, 'Ferrari 296 GT3', new Actor('1000', 'Manager'));

        return $this->event->entries()->sole()->id;
    }

    /** @param array<string, array{0: string, 1?: string}> $drivers */
    private function save(array $drivers, int $version = 1)
    {
        return $this->signedInAs(self::MANAGER)->put(route('team.manage.line-up', $this->event), [
            'line_up_version' => $version,
            'drivers' => array_map(fn (array $choice) => ['place' => $choice[0], 'reason' => $choice[1] ?? null], $drivers),
        ]);
    }
}
