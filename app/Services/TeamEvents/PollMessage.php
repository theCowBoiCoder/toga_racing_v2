<?php

namespace App\Services\TeamEvents;

use App\Models\RaceEvent;
use Carbon\CarbonInterface;

/** Renders an event as the Discord message drivers see. Contains no driver names. */
class PollMessage
{
    private const COLOR = 1706828;

    /** @return array<string, mixed> */
    public function embed(RaceEvent $event): array
    {
        $details = [$this->text($event->simulator), $event->raceTypeLabel(), $this->text($event->track, 160)];
        if ($event->duration_minutes) {
            $details[] = self::duration($event->duration_minutes);
        }

        $fields = $event->slots->values()->map(fn ($slot, int $index) => [
            'name' => $event->slots->count() > 1 ? 'Option '.($index + 1) : 'Date and time',
            'value' => $this->when($slot->starts_at),
        ])->all();
        $fields[] = ['name' => 'Classes', 'value' => $this->text($event->classes->pluck('name')->implode(', '), 1000), 'inline' => true];
        if ($event->required_drivers) {
            $fields[] = ['name' => 'Drivers needed', 'value' => (string) $event->required_drivers, 'inline' => true];
        }
        if ($event->response_deadline_at) {
            $fields[] = ['name' => 'Respond by', 'value' => $this->when($event->response_deadline_at), 'inline' => true];
        }

        return [
            'title' => '🏁 '.$this->text($event->name, 180),
            'description' => implode(' · ', $details),
            'color' => self::COLOR,
            'fields' => $fields,
            'footer' => ['text' => self::footer($event)],
        ];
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

    /** Discord shows each reader these timestamps in their own timezone. */
    private function when(CarbonInterface $instant): string
    {
        return "<t:{$instant->getTimestamp()}:F> · <t:{$instant->getTimestamp()}:R>";
    }

    /** User text is shown literally: no markdown, links or mentions. */
    private function text(string $value, int $limit = 250): string
    {
        $value = mb_substr(trim($value), 0, $limit);

        return preg_replace(['/([\\\\*_~`|>\[\]#])/', '/@/'], ['\\\\$1', "@\u{200B}"], $value);
    }
}
