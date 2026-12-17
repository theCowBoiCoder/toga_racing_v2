<?php

namespace App\Jobs;

use App\Enums\Availability;
use App\Models\RaceEvent;
use App\Services\Discord\DiscordApi;
use App\Services\TeamEvents\AvailabilitySummary;
use App\Services\TeamEvents\PollMessage;
use App\Services\TeamEvents\SlotSummary;
use App\Services\TeamEvents\TeamRoster;
use Illuminate\Support\Collection;

/** Completes a manager's private "view" reply with named answers. */
class ReplyWithEventSummary extends TeamEventJob
{
    public int $tries = 3;

    public function __construct(public int $eventId, public string $applicationId, public string $interactionToken)
    {
        $this->useTeamQueue();
    }

    public function backoff(): array
    {
        return [2, 5];
    }

    public function handle(DiscordApi $discord, TeamRoster $roster): void
    {
        $event = RaceEvent::findOrFail($this->eventId);
        $summary = AvailabilitySummary::for($event, $roster->eligibleFor($event));

        $discord->request('patch', "webhooks/{$this->applicationId}/{$this->interactionToken}/messages/@original", [
            'content' => mb_substr('**'.PollMessage::text($event->name, 180)."** · {$event->status->label()}\n".implode("\n", array_map(PollMessage::text(...), $summary->advice())), 0, 2000),
            'embeds' => $summary->slots->map(fn (SlotSummary $slot) => ['fields' => $this->fields($slot)] + [
                'description' => "<t:{$slot->slot->starts_at->getTimestamp()}:F>",
            ])->values()->all(),
            'components' => [['type' => 1, 'components' => [['type' => 2, 'style' => 5, 'label' => 'Open event page', 'url' => route('team.manage.show', $event)]]]],
            'allowed_mentions' => ['parse' => []],
        ]);
    }

    private function fields(SlotSummary $slot): array
    {
        $fields = array_map(fn (Availability $status) => [
            'name' => "{$status->emoji()} {$status->label()} ({$slot->count($status)})",
            'value' => $this->names($slot->with($status)->map(fn ($response) => $response->discord_name
                .($response->classes->isEmpty() ? '' : " ({$response->classes->pluck('name')->implode(', ')})"))),
            'inline' => true,
        ], Availability::cases());
        if ($slot->missing !== null) {
            $fields[] = ['name' => "No answer ({$slot->missing->count()})", 'value' => $this->names($slot->missing->map->name), 'inline' => true];
        }

        return $fields;
    }

    /** Ten dates must share one message's 6,000 characters. The event page has the full list. */
    private function names(Collection $names): string
    {
        $text = PollMessage::text($names->implode(', '), 120);

        return $text === '' ? 'None' : $text.(mb_strlen($text) === 120 ? '…' : '');
    }
}
