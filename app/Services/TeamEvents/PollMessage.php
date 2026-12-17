<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use App\Models\RaceEventResponse;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Renders an event as the Discord message drivers see, including who has answered what. */
class PollMessage
{
    private const COLOR = 1706828;

    /** Discord allows 6000 characters across an embed. The rest is headroom for "+3 more". */
    private const EMBED_LIMIT = 5700;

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
            'value' => $this->when($slot->starts_at),
        ])->all();
        $fields[] = ['name' => 'Classes', 'value' => self::text($event->classes->pluck('name')->implode(', '), 1000), 'inline' => true];
        if ($event->required_drivers) {
            $fields[] = ['name' => 'Drivers needed', 'value' => (string) $event->required_drivers, 'inline' => true];
        }
        if ($event->response_deadline_at && ! $confirmed) {
            $fields[] = ['name' => 'Respond by', 'value' => $this->when($event->response_deadline_at), 'inline' => true];
        }

        $embed = [
            'title' => match ($event->status) {
                RaceEventStatus::Closed => $confirmed ? '✅ Confirmed: ' : '🔒 Closed: ',
                RaceEventStatus::Cancelled => '🚫 Cancelled: ',
                default => '🏁 ',
            }.self::text($event->name, 180),
            'description' => implode(' · ', $details).($event->isDraft() || $event->acceptsResponses()
                ? "\n\n".($event->slots->count() > 1 ? 'Choose a date, press' : 'Press').' Available or Maybe, then pick every class you can drive.' : ''),
            'color' => self::COLOR,
            'fields' => $fields,
            'footer' => ['text' => self::footer($event)],
        ];

        return $summary ? $this->withAnswers($embed, $event, $summary) : $embed;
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

    /** Adds who has answered. One date gets a section for each answer; several dates get a line for each. */
    private function withAnswers(array $embed, RaceEvent $event, AvailabilitySummary $summary): array
    {
        $slots = $event->confirmedSlot ? $event->slots->where('id', $event->confirmed_slot_id)->values() : $event->slots->values();
        if ($slots->count() !== 1) {
            return $this->withAnswerLines($embed, $event, $summary);
        }

        $slot = $summary->slots[$slots->first()->id];
        foreach ($embed['fields'] as &$field) {
            if ($field['name'] === 'Classes' && $slot->responses->isNotEmpty()) {
                $field['value'] = mb_substr($this->classTotals($event, $slot), 0, 1000);
            }
        }
        unset($field);
        foreach (Availability::cases() as $status) {
            $embed['fields'][] = [
                'name' => "{$status->emoji()} {$status->label()} ({$slot->count($status)})",
                'value' => $this->names($slot->with($status), $status === Availability::Available ? 950 : 600, "\n", ' · %s') ?: '–',
                'inline' => $status !== Availability::Available,
            ];
        }

        return $embed;
    }

    /** Shares out the space Discord allows between the dates. Expects the dates to be the first fields. */
    private function withAnswerLines(array $embed, RaceEvent $event, AvailabilitySummary $summary): array
    {
        $slots = $event->slots->values()->map(fn ($slot) => $summary->slots[$slot->id]);
        $classes = $slots->map(fn (SlotSummary $slot) => $slot->responses->isEmpty() ? 'No answers yet' : mb_substr($this->classTotals($event, $slot), 0, 240));
        $used = mb_strlen($embed['title'].$embed['description'].$embed['footer']['text'].$classes->implode(''))
            + collect($embed['fields'])->sum(fn (array $field) => mb_strlen($field['name'].$field['value']));
        $each = min(650, intdiv(self::EMBED_LIMIT - $used, max(1, $slots->count())));

        foreach ($slots as $index => $slot) {
            $space = $each - 48;
            $lines = [];
            foreach (Availability::cases() as $status) {
                if ($count = $slot->count($status)) {
                    $names = $this->names($slot->with($status), $space, ', ', ' (%s)');
                    $space = max(0, $space - mb_strlen($names));
                    $lines[] = "{$status->emoji()} **{$count}** · {$names}";
                }
            }
            $embed['fields'][$index]['value'] .= "\n".implode("\n", [...$lines, $classes[$index]]);
        }

        return $embed;
    }

    /** @param Collection<int, RaceEventResponse> $responses */
    private function names(Collection $responses, int $space, string $separator, string $classes): string
    {
        $text = '';
        foreach ($responses->values() as $index => $response) {
            $name = ($index ? $separator : '').self::text($response->discord_name, 40)
                .($response->classes->isEmpty() ? '' : sprintf($classes, self::text($response->classes->pluck('name')->implode(', '), 60)));
            if (mb_strlen($text.$name) > $space) {
                return $text.($index ? $separator : '').'+'.($responses->count() - $index).' more';
            }
            $text .= $name;
        }

        return $text;
    }

    private function classTotals(RaceEvent $event, SlotSummary $slot): string
    {
        return $event->classes->map(fn ($class) => self::text($class->name, 60).': '
            .($slot->classCount($class->id, Availability::Available) + $slot->classCount($class->id, Availability::Maybe)))->implode(' · ');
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
