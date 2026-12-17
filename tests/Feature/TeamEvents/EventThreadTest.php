<?php

namespace Tests\Feature\TeamEvents;

use App\Jobs\SyncEventThread;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\EventThreads;
use Illuminate\Support\Facades\Http;

class EventThreadTest extends TeamEventsTestCase
{
    private RaceEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('team_events.threads_enabled', true);
        $this->event = RaceEvent::factory()->open()->create();
        $this->event->update(['status' => 'closed', 'confirmed_slot_id' => $this->event->slots->first()->id]);
        foreach (['2000', '2001'] as $id) {
            $this->event->selections()->create(['discord_user_id' => $id, 'discord_name' => "Member {$id}", 'role' => 'reserve']);
        }
    }

    public function test_a_private_thread_is_made_once_for_the_line_up_only(): void
    {
        $this->request()->assertSessionHasNoErrors();
        $this->request();

        $created = $this->discordCalls('POST', '#/channels/600/threads$#');
        $this->assertCount(1, $created);
        $this->assertSame([12, false, "6 Hours of Spa · #{$this->event->id}"], [$created[0]['type'], $created[0]['invitable'], $created[0]['name']]);
        $this->assertSame(['2000', '2001'], $this->membersIn('PUT'));
        $this->assertSame('5000', $this->event->fresh()->thread_id);
    }

    public function test_leaving_the_line_up_or_the_team_removes_access(): void
    {
        $this->request();
        $this->event->selections()->where('discord_user_id', '2000')->update(['removed_at' => now()]);
        $this->members['2001'] = [];
        $this->discord = fn ($request) => $request->method() === 'DELETE' ? Http::response([], str_contains($request->url(), '2000') ? 404 : 204) : null;
        app(EventThreads::class)->sync($this->event->id);
        $this->assertSame(['2000', '2001'], $this->membersIn('DELETE'));
        $this->assertNull($this->event->fresh()->thread_error);
    }

    public function test_a_lost_reply_is_recovered_without_a_second_thread(): void
    {
        $this->event->update(['thread_requested_at' => now(), 'thread_channel_id' => '600']);
        $this->discord = fn ($request) => $request->method() === 'POST' ? Http::response([], 502) : null;
        $this->assertThrows(fn () => app(EventThreads::class)->sync($this->event->id), DiscordApiException::class);

        $thread = ['id' => '7777', 'type' => 12, 'owner_id' => '555', 'parent_id' => '600', 'name' => "6 Hours of Spa · #{$this->event->id}"];
        $this->discord = fn ($request) => str_contains($request->url(), 'threads/active') ? Http::response(['threads' => [['id' => '1', 'owner_id' => '2000'] + $thread, $thread]]) : null;
        app(EventThreads::class)->sync($this->event->id);
        $this->assertSame('7777', $this->event->fresh()->thread_id, 'Someone else’s thread with the same name is not used.');
        $this->assertCount(1, $this->discordCalls('POST', '#/threads$#'));
    }

    public function test_cancelling_marks_and_archives_the_thread(): void
    {
        $this->request();
        $this->signedInAs(self::MANAGER)->post(route('team.manage.cancel', $this->event));
        $edit = $this->discordCalls('PATCH', '#/channels/5000$#')[0];
        $this->assertStringStartsWith('Cancelled: ', $edit['name']);
        $this->assertSame([true, true], [$edit['archived'], $edit['locked']]);
        $this->assertNotNull($this->event->fresh()->thread_archived_at);
        $this->request()->assertSessionHasErrors('line_up');
    }

    public function test_finished_events_are_archived_a_day_later(): void
    {
        $this->request();
        $this->travelTo($this->event->confirmedSlot->starts_at->addHours(6 + 24)->subMinute());
        $this->artisan('race-events:archive-threads');
        $this->assertNull($this->event->fresh()->thread_archived_at);
        $this->travel(1)->minutes();
        $this->artisan('race-events:archive-threads')->assertSuccessful();
        $this->assertNotNull($this->event->fresh()->thread_archived_at);
    }

    public function test_failures_are_shown_or_retried(): void
    {
        $this->discord = fn ($request) => $request->method() === 'POST' ? Http::response(['message' => 'Missing Permissions'], 403) : null;
        $this->request();
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()->assertSee('Missing Permissions');

        $this->discord = fn () => Http::response(['retry_after' => 4], 429);
        $job = (new SyncEventThread($this->event->id))->withFakeQueueInteractions();
        $job->handle(app(EventThreads::class));
        $job->assertReleased(delay: 4);
    }

    public function test_threads_are_optional_and_manager_only(): void
    {
        $this->signedInAs(self::DRIVER)->post(route('team.manage.thread', $this->event))->assertForbidden();
        config()->set('team_events.threads_enabled', false);
        $this->request()->assertSessionHasErrors('line_up');
        $this->signedInAs(self::MANAGER)->get(route('team.manage.show', $this->event))->assertOk()->assertDontSee('discussion thread');
        $this->assertSame([], $this->discordCalls('POST', '#/threads$#'));
    }

    private function request()
    {
        return $this->signedInAs(self::MANAGER)->post(route('team.manage.thread', $this->event));
    }

    private function membersIn(string $method): array
    {
        return collect($this->discordCalls($method, '#/thread-members/#'))->map(fn ($request) => basename($request->url()))->unique()->sort()->values()->all();
    }
}
