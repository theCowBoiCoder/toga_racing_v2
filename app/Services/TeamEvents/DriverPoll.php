<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Models\RaceEvent;
use App\Models\RaceEventResponse;
use App\Models\RaceEventSlot;
use App\Services\Discord\InteractionReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * The private panel a driver uses in Discord to answer a poll. Controls carry
 * "race:{action}:{event}:{poll version}[:{slot}[:{status}]]", or for a class
 * "race:class:{event}:{poll version}:{slot}:{class}:{on|off}".
 *
 * Actions on the shared poll message: slot, mine, answer. Actions inside the
 * driver's own panel: show, set, class. "classes" is the menu in replies sent
 * before classes had buttons.
 */
class DriverPoll
{
    private const ON_POLL_MESSAGE = ['slot', 'mine', 'answer'];

    private const IN_PANEL = ['show', 'set', 'class', 'classes'];

    public function __construct(private readonly Responses $responses) {}

    public function handles(string $action): bool
    {
        return in_array($action, [...self::ON_POLL_MESSAGE, ...self::IN_PANEL], true);
    }

    /** @param list<string> $arguments everything after "race:{action}:" */
    public function handle(string $action, array $arguments, array $payload, TeamMember $member): JsonResponse
    {
        [$eventId, $version, $slotId, $status, $wanted] = $arguments + [0, 0, null, null, null];
        $values = array_map(strval(...), (array) data_get($payload, 'data.values', []));
        $event = RaceEvent::with('slots', 'classes')->find((int) $eventId);

        try {
            $this->assertUsable($event, $action, (int) $version, $payload, $member);

            if (in_array($action, ['slot', 'show'], true)) {
                $slotId = $values[0] ?? null;
            }
            $slot = $slotId === null ? null : $event->slots->firstWhere('id', (int) $slotId);
            if ($slotId !== null && ! $slot) {
                $this->refuse('That date and time is not part of this event.');
            }

            $notice = match ($action) {
                'answer', 'set' => $this->save($event, $slot, $member, Availability::tryFrom((string) $status) ?? $this->refuse('Choose Available, Maybe or Unavailable.'), null, $payload),
                'class' => $this->saved($this->responses->chooseClass(
                    $event->id, $slot->id, $member->actor(), (int) $status, $wanted === 'on', $event->poll_version, self::snowflakeTime((string) $payload['id']),
                ), $payload),
                'classes' => $this->save($event, $slot, $member, null, array_map(intval(...), $values), $payload),
                default => null,
            };
        } catch (ValidationException $exception) {
            // A panel keeps its place; the shared poll message is never replaced with one driver's error.
            return InteractionReply::privately('⚠️ '.$exception->getMessage());
        }

        $panel = $this->panel($event, $member, $slot ?? ($event->slots->count() === 1 ? $event->slots->first() : null));
        $content = trim(($notice ? "**{$notice}**\n\n" : '').$this->overview($event, $member).$this->nextStep($event, $member, $slot ?? null));

        return in_array($action, self::IN_PANEL, true)
            ? InteractionReply::update($content, ['components' => $panel])
            : InteractionReply::privately($content, ['components' => $panel]);
    }

    private function assertUsable(?RaceEvent $event, string $action, int $version, array $payload, TeamMember $member): void
    {
        $isCurrentMessage = $event && $event->discord_message_id !== null
            && (string) ($payload['channel_id'] ?? '') === $event->discord_channel_id
            && (in_array($action, self::IN_PANEL, true) || (string) data_get($payload, 'message.id') === $event->discord_message_id);

        if (! $isCurrentMessage) {
            $this->refuse('This poll is no longer available.');
        }
        if (! $member->canRespondTo($event)) {
            $this->refuse('This poll is for drivers with a different team role.');
        }
        if (! $event->acceptsResponses()) {
            $this->refuse('This poll is closed.');
        }
        if ($event->poll_version !== $version) {
            $this->refuse('This event has changed. Use the controls on the latest poll message.');
        }
    }

    private function save(RaceEvent $event, RaceEventSlot $slot, TeamMember $member, ?Availability $status, ?array $classIds, array $payload): string
    {
        return $this->saved($this->responses->record(
            $event->id, $slot->id, $member->actor(), $status, $classIds, $event->poll_version, self::snowflakeTime((string) $payload['id']),
        ), $payload);
    }

    private function saved(RaceEventResponse $response, array $payload): string
    {
        return $response->acted_at_ms > self::snowflakeTime((string) $payload['id']) ? 'A newer response was already saved.' : 'Saved.';
    }

    private function overview(RaceEvent $event, TeamMember $member): string
    {
        $responses = $this->ownResponses($event, $member);
        $lines = $event->slots->map(function (RaceEventSlot $slot) use ($responses) {
            $response = $responses->get($slot->id);
            $answer = $response
                ? $response->status->emoji().' '.$response->status->label().($response->classes->isEmpty() ? '' : ' · '.PollMessage::text($response->classes->pluck('name')->implode(', ')))
                : 'No response yet';

            return "<t:{$slot->starts_at->getTimestamp()}:f>\n{$answer}";
        });

        return '**'.PollMessage::text($event->name, 180)."**\n".$lines->implode("\n");
    }

    private function nextStep(RaceEvent $event, TeamMember $member, ?RaceEventSlot $slot): string
    {
        $slot ??= $event->slots->count() === 1 ? $event->slots->first() : null;
        $response = $slot ? $this->ownResponses($event, $member)->get($slot->id) : null;
        $step = match (true) {
            $slot === null => 'Choose a date below.',
            $response === null => 'Tap every class you can drive, or just **Available**, **Maybe** or **Unavailable**. Each tap saves.',
            $response->status !== Availability::Unavailable && $response->classes->isEmpty() => 'Now tap every class you can drive. Each tap saves, and tapping again removes it.',
            default => null,
        };

        return $step ? "\n\n👉 {$step}" : '';
    }

    /** @return list<array<string, mixed>> */
    private function panel(RaceEvent $event, TeamMember $member, ?RaceEventSlot $slot): array
    {
        $key = "{$event->id}:{$event->poll_version}";
        $rows = [];
        if ($event->slots->count() > 1) {
            $rows[] = [PollMessage::slotSelect($event, "race:show:{$key}", 'Choose a date', $slot?->id)];
        }
        if ($slot) {
            $response = $this->ownResponses($event, $member)->get($slot->id);
            $rows[] = array_map(fn (Availability $status) => [
                'type' => 2,
                'style' => $response?->status === $status ? PollMessage::buttonStyle($status) : 2,
                'label' => $status->label(),
                'custom_id' => "race:set:{$key}:{$slot->id}:{$status->value}",
            ], Availability::cases());

            // Buttons, because Discord only sends a menu's choices once it closes. Five fit in a row.
            $chosen = $response?->classes->modelKeys() ?? [];
            $buttons = $event->classes->map(function ($class) use ($chosen, $key, $slot) {
                $isChosen = in_array($class->id, $chosen, true);

                return [
                    'type' => 2,
                    'style' => $isChosen ? 3 : 2,
                    'label' => ($isChosen ? '✓ ' : '').$class->name,
                    'custom_id' => "race:class:{$key}:{$slot->id}:{$class->id}:".($isChosen ? 'off' : 'on'),
                ];
            });
            array_push($rows, ...$buttons->chunk(5)->map(fn ($row) => $row->values()->all())->values()->all());
        }

        return array_map(fn (array $components) => ['type' => 1, 'components' => $components], $rows);
    }

    private function ownResponses(RaceEvent $event, TeamMember $member)
    {
        return $event->responses()->valid()->with('classes')
            ->where('discord_user_id', $member->discordId)->get()->keyBy('race_event_slot_id');
    }

    /** Discord IDs contain the millisecond at which they were created. */
    private static function snowflakeTime(string $id): int
    {
        return ((int) $id >> 22) + 1420070400000;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['response' => $message]);
    }
}
