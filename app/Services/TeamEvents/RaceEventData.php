<?php

namespace App\Services\TeamEvents;

use App\Models\RaceEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Validated event details. Every entry point (web form, slash command) builds one of these. */
final readonly class RaceEventData
{
    /**
     * @param  array<string, mixed>  $attributes  columns on race_events
     * @param  list<CarbonImmutable>  $slots  UTC, ascending, unique
     * @param  list<string>  $classes  unique ignoring case
     */
    private function __construct(public array $attributes, public array $slots, public array $classes) {}

    /**
     * Slots are ['at' => 'Y-m-d H:i', 'occurrence' => 'first'|'second'|null], local to `timezone`.
     *
     * @param  array<string, mixed>  $input
     * @param  RaceEvent|null  $event  the event being edited
     */
    public static function fromInput(array $input, ?RaceEvent $event = null): self
    {
        $options = self::options($event);
        $simulator = $input['simulator'] ?? null;
        $input = [...$input, ...(is_string($simulator) ? $options['routing'][$simulator] ?? [] : [])];
        $input['classes'] = collect((array) ($input['classes'] ?? []))
            ->map(fn ($name) => is_string($name) ? trim($name) : $name)->filter()->values()->all();
        $input['slots'] = collect((array) ($input['slots'] ?? []))
            ->filter(fn ($slot) => ! is_array($slot) || filled($slot['at'] ?? null))->values()->all();

        $data = Validator::make($input, self::rules($options), [
            'classes.required' => 'Add at least one car class.',
            'classes.*.distinct' => 'Each car class can only be listed once.',
            'slots.required' => 'Add at least one date and time.',
            'discord_channel_id.*' => 'Choose one of the configured Discord channels.',
        ], [
            'slots.*.at' => 'date and time',
            'classes.*' => 'car class',
        ])->validate();

        $errors = [];
        $slots = [];
        foreach ($data['slots'] as $index => $slot) {
            try {
                $instant = LocalTime::toUtc($slot['at'], $data['timezone'], $slot['occurrence'] ?? null);
                if (isset($slots[$instant->getTimestamp()])) {
                    $errors["slots.{$index}.at"] = 'Each date and time can only be listed once.';
                }
                $slots[$instant->getTimestamp()] = $instant;
            } catch (InvalidArgumentException $exception) {
                $errors["slots.{$index}.at"] = $exception->getMessage();
            }
        }
        ksort($slots);

        $deadline = null;
        if (filled($data['response_deadline'] ?? null)) {
            try {
                $deadline = LocalTime::toUtc($data['response_deadline'], $data['timezone'], $data['response_deadline_occurrence'] ?? null);
                if ($slots !== [] && $deadline->greaterThan(reset($slots))) {
                    $errors['response_deadline'] = 'The response deadline must not be after the earliest date and time.';
                }
            } catch (InvalidArgumentException $exception) {
                $errors['response_deadline'] = $exception->getMessage();
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new self([
            'name' => $data['name'],
            'simulator' => $data['simulator'],
            'race_type' => $data['race_type'],
            'track' => $data['track'],
            'duration_minutes' => self::integer($data['duration_minutes'] ?? null),
            'timezone' => $data['timezone'],
            'required_drivers' => self::integer($data['required_drivers'] ?? null),
            'response_deadline_at' => $deadline,
            'discord_channel_id' => $data['discord_channel_id'],
            'audience_role_id' => ($data['audience_role_id'] ?? null) ?: null,
        ], array_values($slots), $data['classes']);
    }

    /**
     * The input that would recreate an existing event, for edit forms and partial edits.
     *
     * @return array<string, mixed>
     */
    public static function toInput(RaceEvent $event): array
    {
        $local = fn ($instant) => $instant ? $event->local($instant)->format('Y-m-d H:i') : null;
        $occurrence = fn ($instant) => $instant ? LocalTime::occurrence($instant, $event->timezone) : null;

        return [
            'name' => $event->name,
            'simulator' => $event->simulator,
            'race_type' => $event->race_type,
            'track' => $event->track,
            'duration_minutes' => $event->duration_minutes,
            'timezone' => $event->timezone,
            'required_drivers' => $event->required_drivers,
            'response_deadline' => $local($event->response_deadline_at),
            'response_deadline_occurrence' => $occurrence($event->response_deadline_at),
            'discord_channel_id' => $event->discord_channel_id,
            'audience_role_id' => $event->audience_role_id,
            'classes' => $event->classes->pluck('name')->all(),
            'slots' => $event->slots->map(fn ($slot) => [
                'at' => $local($slot->starts_at), 'occurrence' => $occurrence($slot->starts_at),
            ])->all(),
        ];
    }

    /**
     * What an event may be given, for the form and for validation. An existing event can always keep
     * what it has, even if its simulator has since been turned off or given another role or channel.
     * `routing` is what each simulator decides, which managers then cannot change.
     *
     * @return array{simulators: list<string>, channels: list<array{id: string, label: string}>, roles: list<array{id: string, label: string}>, routing: array<string, array<string, ?string>>}
     */
    public static function options(?RaceEvent $event = null): array
    {
        $settings = app(SimulatorSettings::class);
        $event = $event?->exists ? $event : null;
        $simulators = collect($settings->activeNames())->when($event, fn ($names) => $names->push($event->simulator)->unique());
        $keeping = fn (array $items, ?string $id, string $label) => $id === null || in_array($id, array_column($items, 'id'), true)
            ? $items : [...$items, ['id' => $id, 'label' => $label]];
        $routing = $simulators->mapWithKeys(fn (string $name) => [$name => $settings->routing($name)])->all();
        if ($event && ! $event->isDraft()) {
            // Already posted, so it stays where it is.
            $routing[$event->simulator] = array_intersect_key($event->only(['discord_channel_id', 'audience_role_id']), $routing[$event->simulator]);
        }

        return [
            'simulators' => $simulators->values()->all(),
            'channels' => $keeping($settings->channels(), $event?->discord_channel_id, 'Current channel'),
            'roles' => $keeping($settings->driverRoles(), $event?->audience_role_id, 'Current role'),
            'routing' => $routing,
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function rules(array $options): array
    {
        return [
            'name' => ['required', 'string', 'max:180'],
            'simulator' => ['required', Rule::in($options['simulators'])],
            'race_type' => ['required', Rule::in(array_keys(config('team_events.race_types')))],
            'track' => ['required', 'string', 'max:160'],
            'duration_minutes' => ['nullable', 'integer', 'between:1,10080'],
            'timezone' => ['required', 'timezone:all'],
            'required_drivers' => ['nullable', 'integer', 'between:1,100'],
            'discord_channel_id' => ['required', Rule::in(array_column($options['channels'], 'id'))],
            'audience_role_id' => ['nullable', Rule::in(array_column($options['roles'], 'id'))],
            'response_deadline' => ['nullable', 'string', 'max:20'],
            'response_deadline_occurrence' => ['nullable', Rule::in(['first', 'second'])],
            'classes' => ['required', 'array', 'max:'.config('team_events.max_classes')],
            'classes.*' => ['string', 'max:60', 'distinct:ignore_case'],
            'slots' => ['required', 'array', 'max:'.config('team_events.max_slots')],
            'slots.*' => ['array'],
            'slots.*.at' => ['required', 'string', 'max:20'],
            'slots.*.occurrence' => ['nullable', Rule::in(['first', 'second'])],
        ];
    }

    private static function integer(mixed $value): ?int
    {
        return filled($value) ? (int) $value : null;
    }
}
