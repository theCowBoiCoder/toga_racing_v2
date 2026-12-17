<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use Carbon\CarbonInterface;

/** Renders an event as the Discord message drivers see. Contains no driver names. */
class PollMessage
{
    private const COLOR = 1706828;

    /** @return array<string, mixed> */
    public function embed(RaceEvent $event, ?AvailabilitySummary $summary = null): array
    {
        $details = [self::text($event->simulator), $event->raceTypeLabel(), self::text($event->track, 160)];
        if ($event->duration_minutes) {
            $details[] = self::duration($event->duration_minutes);
        }

        $confirmed = $event->confirmedSlot;
        $fields = $confirmed ? [['name' => 'Confirmed date', 'value' => $this->when($confirmed->starts_at)]] : $event->slots->values()->map(fn ($slot, int $index) => [
            'name' => $event->slots->count() > 1 ? 'Option '.($index + 1) : 'Date and time',
            'value' => $this->when($slot->starts_at).($summary ? "\n".$this->totals($event, $summary->slots[$slot->id]) : ''),
        ])->all();
        $fields[] = ['name' => 'Classes', 'value' => self::text($event->classes->pluck('name')->implode(', '), 1000), 'inline' => true];
        if ($event->required_drivers) {
            $fields[] = ['name' => 'Drivers needed', 'value' => (string) $event->required_drivers, 'inline' => true];
        }
        if ($event->response_deadline_at && ! $confirmed) {
            $fields[] = ['name' => 'Respond by', 'value' => $this->when($event->response_deadline_at), 'inline' => true];
        }

        return [
            'title' => match ($event->status) {
                RaceEventStatus::Closed => $confirmed ? '✅ Confirmed: ' : '🔒 Closed: ',
                RaceEventStatus::Cancelled => '🚫 Cancelled: ',
                default => '🏁 ',
            }.self::text($event->name, 180),
            'description' => implode(' · ', $details),
            'color' => self::COLOR,
            'fields' => $fields,
            'footer' => ['text' => self::footer($event)],
        ];
    }

    /** @return array<string, mixed> the request body that creates the poll message */
    public function toPublish(RaceEvent $event): array
    {
        $roles = $event->audience_role_id ? [$event->audience_role_id] : array_column(app(SimulatorSettings::class)->driverRoles(), 'id');

        return [
            'content' => implode(' ', array_map(fn (string $role) => "<@&{$role}>", $roles)),
            'allowed_mentions' => ['parse' => [], 'roles' => $roles],
            'embeds' => [$this->embed($event)],
            'components' => $this->components($event),
            // Discord returns the original message if the same nonce is sent again within a few minutes.
            'nonce' => "race-event-{$event->id}",
            'enforce_nonce' => true,
        ];
    }

    /** @return list<array<string, mixed>> nothing to press once the poll has ended */
    public function components(RaceEvent $event): array
    {
        if (! $event->isDraft() && ! $event->acceptsResponses()) {
            return [];
        }

        $key = "{$event->id}:{$event->poll_version}";
        $answers = $event->slots->count() === 1
            ? array_map(fn (Availability $status) => [
                'type' => 2,
                'style' => self::buttonStyle($status),
                'label' => $status->label(),
                'custom_id' => "race:answer:{$key}:{$event->slots->first()->id}:{$status->value}",
            ], Availability::cases())
            : [self::slotSelect($event, "race:slot:{$key}", 'Choose a date to respond')];

        return [
            ['type' => 1, 'components' => $answers],
            ['type' => 1, 'components' => [
                ['type' => 2, 'style' => 2, 'label' => 'My responses', 'custom_id' => "race:mine:{$key}"],
                ['type' => 2, 'style' => 5, 'label' => 'Open on the website', 'url' => route('team.events.show', $event)],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    public static function slotSelect(RaceEvent $event, string $customId, string $placeholder, ?int $selected = null): array
    {
        return [
            'type' => 3,
            'custom_id' => $customId,
            'placeholder' => $placeholder,
            'options' => $event->slots->values()->map(fn ($slot, int $index) => [
                'label' => $event->formatLocal($slot->starts_at),
                'description' => 'Option '.($index + 1),
                'value' => (string) $slot->id,
                'default' => $slot->id === $selected,
            ])->all(),
        ];
    }

    public static function buttonStyle(Availability $status): int
    {
        return match ($status) {
            Availability::Available => 3,
            Availability::Maybe => 1,
            Availability::Unavailable => 4,
        };
    }

    /** Identifies our own message for an event when a publish has to be reconciled by hand. */
    public static function footer(RaceEvent $event): string
    {
        return "Toga Racing · Event #{$event->id} · Times shown in your timezone";
    }

    public static function duration(int $minutes): string
    {
        return $minutes % 60 === 0 ? ($minutes / 60).'h race' : ($minutes > 60 ? intdiv($minutes, 60).'h '.($minutes % 60).'m race' : "{$minutes} minute race");
    }

    private function totals(RaceEvent $event, SlotSummary $slot): string
    {
        $answers = implode(' · ', array_map(fn (Availability $status) => $status->emoji().' '.$slot->count($status), Availability::cases()));
        $classes = $event->classes->map(fn ($class) => self::text($class->name, 60).' '
            .($slot->classCount($class->id, Availability::Available) + $slot->classCount($class->id, Availability::Maybe)));

        return $answers."\n".mb_substr($classes->implode(' · '), 0, 280);
    }

    /** Discord shows each reader these timestamps in their own timezone. */
    private function when(CarbonInterface $instant): string
    {
        return "<t:{$instant->getTimestamp()}:F> · <t:{$instant->getTimestamp()}:R>";
    }

    /** User text is shown literally: no markdown, links or mentions. */
    public static function text(string $value, int $limit = 250): string
    {
        $escaped = preg_replace(['/([\\\\*_~`|>\[\]#])/', '/@/'], ['\\\\$1', "@\u{200B}"], trim($value));

        // Never cut an escape sequence in half.
        return preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\\\\$/', '$1', mb_substr($escaped, 0, $limit));
    }
}
