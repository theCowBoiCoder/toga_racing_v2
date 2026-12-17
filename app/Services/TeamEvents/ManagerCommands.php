<?php

namespace App\Services\TeamEvents;

use App\Enums\RaceEventStatus;
use App\Jobs\ReplyWithEventSummary;
use App\Models\RaceEvent;
use App\Services\Discord\InteractionReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * The /race-event command and the buttons on its replies. Every reply is private to the
 * manager. Nothing here calls Discord directly, so replies fit its three-second limit.
 */
class ManagerCommands
{
    public const NAME = 'race-event';

    private const BUTTONS = ['publish', 'cancel'];

    /** Slash command option => event input. */
    private const FIELDS = [
        'name' => 'name',
        'simulator' => 'simulator',
        'type' => 'race_type',
        'track' => 'track',
        'length' => 'duration_minutes',
        'timezone' => 'timezone',
        'drivers-needed' => 'required_drivers',
        'channel' => 'discord_channel_id',
        'audience' => 'audience_role_id',
    ];

    public function __construct(
        private readonly RaceEvents $events,
        private readonly PollPublisher $publisher,
        private readonly PollMessage $message,
    ) {}

    /** @return array<string, mixed> the definition registered with Discord */
    public static function definition(): array
    {
        $choices = fn (array $items) => array_map(fn ($name, $value) => ['name' => mb_substr((string) $name, 0, 100), 'value' => (string) $value], $items, array_keys($items));
        $same = fn (array $names) => array_combine($names, $names);
        $text = fn (string $name, string $description, array $extra = []) => ['type' => 3, 'name' => $name, 'description' => $description] + $extra;
        $number = fn (string $name, string $description, int $max) => ['type' => 4, 'name' => $name, 'description' => $description, 'min_value' => 1, 'max_value' => $max];

        $main = [
            $text('name', 'Event name', ['max_length' => 180]),
            $text('simulator', 'Simulator', ['choices' => $choices($same(config('team_events.simulators')))]),
            $text('type', 'Race type', ['choices' => $choices(config('team_events.race_types'))]),
            $text('track', 'Track', ['max_length' => 160]),
            $text('classes', 'Car classes, separated by commas. For example: GT3, LMP2'),
            $text('dates', 'Dates as YYYY-MM-DD HH:MM, separated by commas'),
        ];
        $extra = [
            $text('deadline', 'Respond by, as YYYY-MM-DD HH:MM'),
            $number('length', 'Race length in minutes', 10080),
            $number('drivers-needed', 'How many drivers the race needs', 100),
            $text('timezone', 'Timezone for the dates. Default '.config('team_events.default_timezone')),
            $text('channel', 'Where to post the poll, unless the simulator has its own channel', ['choices' => $choices(array_column(config('team_events.channels'), 'label', 'id'))]),
            $text('audience', 'Limit responses to one driver role, unless the simulator has its own', ['choices' => $choices(array_column(config('team_events.driver_roles'), 'label', 'id'))]),
        ];
        $event = $text('event', 'Start typing the event name', ['required' => true, 'autocomplete' => true]);
        $subcommand = fn (string $name, string $description, array $options = []) => ['type' => 1, 'name' => $name, 'description' => $description, 'options' => $options];

        return [
            'name' => self::NAME,
            'type' => 1,
            'description' => 'Manage team race availability polls',
            'contexts' => [0],
            'options' => [
                $subcommand('create', 'Create a draft poll', [...array_map(fn (array $option) => $option + ['required' => true], $main), ...$extra]),
                $subcommand('edit', 'Change a draft or open poll. Only fill in what should change', [$event, ...$main, ...$extra]),
                $subcommand('list', 'Show current events'),
                $subcommand('view', 'See who can race', [$event]),
                $subcommand('publish', 'Post a draft to Discord', [$event]),
                $subcommand('close', 'Stop responses', [$event]),
                $subcommand('cancel', 'Cancel an event', [$event]),
                $subcommand('duplicate', 'Copy an event to a new draft', [$event]),
            ],
        ];
    }

    public function handlesButton(string $action): bool
    {
        return in_array($action, self::BUTTONS, true);
    }

    public function button(string $action, string $eventId, TeamMember $member): JsonResponse
    {
        return $this->guarded($member, fn () => match ($action) {
            'publish' => $this->publish($this->find($eventId), $member, InteractionReply::update(...)),
            'cancel' => $this->cancel($this->find($eventId), $member),
        });
    }

    public function command(array $payload, TeamMember $member): JsonResponse
    {
        $subcommand = (string) data_get($payload, 'data.options.0.name');
        $options = collect((array) data_get($payload, 'data.options.0.options', []))->pluck('value', 'name')->all();
        $event = fn () => $this->find((string) ($options['event'] ?? ''));

        return $this->guarded($member, fn () => match ($subcommand) {
            'create' => $this->draftReply($this->events->createDraft(RaceEventData::fromInput($this->input($options, [
                'timezone' => config('team_events.default_timezone'),
                // Never another simulator's channel.
                'discord_channel_id' => collect(config('team_events.channels'))->first(fn (array $channel) => ! in_array(mb_strtolower($channel['label']), array_map(mb_strtolower(...), config('team_events.simulators')), true))['id'] ?? null,
            ])), $member->actor()), 'Draft saved. Nothing has been posted yet.'),
            'edit' => $this->edit($event(), $options, $member),
            'list' => $this->list(),
            'view' => $this->view($event(), $payload),
            'publish' => $this->publish($event(), $member, InteractionReply::privately(...)),
            'close' => $this->close($event(), $member),
            'cancel' => $this->confirmCancel($event()),
            'duplicate' => $this->draftReply($this->events->duplicate($event(), $member->actor()), 'Copied to a new draft. Set the new dates before you publish it.'),
            default => InteractionReply::privately('That command is not available.'),
        });
    }

    /** Suggests events while a manager types. Reveals nothing to anyone else. */
    public function autocomplete(array $payload, ?TeamMember $member): JsonResponse
    {
        $focused = collect((array) data_get($payload, 'data.options.0.options', []))->firstWhere('focused', true);
        $typed = trim((string) ($focused['value'] ?? ''));
        $events = $member?->isManager()
            ? RaceEvent::with('slots')->when($typed !== '', fn ($query) => $query->whereLike('name', "%{$typed}%"))->latest('id')->limit(25)->get()
            : collect();

        return response()->json(['type' => 8, 'data' => ['choices' => $events->map(fn (RaceEvent $event) => [
            'name' => mb_substr("#{$event->id} {$event->name} ({$event->status->label()})", 0, 100),
            'value' => (string) $event->id,
        ])->all()]]);
    }

    private function guarded(TeamMember $member, callable $action): JsonResponse
    {
        if (! $member->isManager()) {
            return InteractionReply::privately('Only TOGA Racing event managers can do that.');
        }

        try {
            return $action();
        } catch (ValidationException $exception) {
            return InteractionReply::privately("⚠️ Nothing was changed:\n- ".collect($exception->errors())->flatten()->unique()->take(10)->implode("\n- "));
        }
    }

    private function edit(RaceEvent $event, array $options, TeamMember $member): JsonResponse
    {
        if (array_diff_key($options, ['event' => true]) === []) {
            return InteractionReply::privately('Fill in the options you want to change, or edit everything on the website.', ['components' => [$this->row($this->link('Edit on the website', route('team.manage.edit', $event)))]]);
        }
        $event = $this->events->update($event, RaceEventData::fromInput($this->input($options, RaceEventData::toInput($event))), $member->actor());

        return $event->isDraft()
            ? $this->draftReply($event, 'Draft updated.')
            : InteractionReply::privately('Event updated. Drivers whose answers were affected are being asked to respond again.');
    }

    private function list(): JsonResponse
    {
        $events = RaceEvent::with('slots')->whereNot('status', RaceEventStatus::Cancelled)
            ->where(fn ($query) => $query->where('status', RaceEventStatus::Draft)->orWhereHas('slots', fn ($slots) => $slots->where('starts_at', '>', now())))
            ->latest('id')->limit(15)->get();
        $lines = $events->map(fn (RaceEvent $event) => "**#{$event->id}** ".PollMessage::text($event->name, 80)." · {$event->status->label()}"
            .($event->slots->isEmpty() ? '' : " · <t:{$event->slots->first()->starts_at->getTimestamp()}:d>"));

        return InteractionReply::privately($lines->isEmpty() ? 'There are no current events.' : $lines->implode("\n"), [
            'components' => [$this->row($this->link('Manage on the website', route('team.manage.index')))],
        ]);
    }

    /** Needs the team list from Discord, so the answer follows from the queue. */
    private function view(RaceEvent $event, array $payload): JsonResponse
    {
        if ($event->isDraft()) {
            return $this->draftReply($event, 'This is still a draft.');
        }
        ReplyWithEventSummary::dispatch($event->id, (string) ($payload['application_id'] ?? ''), (string) ($payload['token'] ?? ''));

        return response()->json(['type' => 5, 'data' => ['flags' => 64]]);
    }

    private function publish(RaceEvent $event, TeamMember $member, callable $reply): JsonResponse
    {
        $this->publisher->request($event, $member->actor());

        return $reply('Publishing '.PollMessage::text($event->name).'. If it does not appear in the channel shortly, check the event page.', [
            'components' => [$this->row($this->link('Open event page', route('team.manage.show', $event)))],
        ]);
    }

    private function close(RaceEvent $event, TeamMember $member): JsonResponse
    {
        $this->events->close($event, $member->actor());

        return InteractionReply::privately('Poll closed. Drivers can no longer respond.');
    }

    private function confirmCancel(RaceEvent $event): JsonResponse
    {
        return InteractionReply::privately('Cancel **'.PollMessage::text($event->name, 180).'**? Drivers who said they could race will be told.', [
            'components' => [$this->row(['type' => 2, 'style' => 4, 'label' => 'Cancel event', 'custom_id' => "race:cancel:{$event->id}"])],
        ]);
    }

    private function cancel(RaceEvent $event, TeamMember $member): JsonResponse
    {
        $this->events->cancel($event, $member->actor());

        return InteractionReply::update('**'.PollMessage::text($event->name, 180).'** has been cancelled.');
    }

    private function draftReply(RaceEvent $event, string $content): JsonResponse
    {
        return InteractionReply::privately($content, [
            'embeds' => [$this->message->embed($event)],
            'components' => [$this->row(
                ['type' => 2, 'style' => 3, 'label' => 'Publish', 'custom_id' => "race:publish:{$event->id}"],
                $this->link('Edit on the website', route('team.manage.edit', $event)),
            )],
        ]);
    }

    /** @return array<string, mixed> $base with the supplied options applied */
    private function input(array $options, array $base): array
    {
        foreach (self::FIELDS as $option => $field) {
            if (array_key_exists($option, $options)) {
                $base[$field] = $options[$option];
            }
        }
        if (isset($options['classes'])) {
            $base['classes'] = explode(',', $options['classes']);
        }
        if (isset($options['dates'])) {
            $base['slots'] = array_map($this->time(...), preg_split('/[,;]/', $options['dates'], flags: PREG_SPLIT_NO_EMPTY));
        }
        if (isset($options['deadline'])) {
            ['at' => $base['response_deadline'], 'occurrence' => $base['response_deadline_occurrence']] = $this->time($options['deadline']);
        }

        return $base;
    }

    /** "2026-10-25 01:30 second" says which of two identical clock times is meant. */
    private function time(string $typed): array
    {
        preg_match('/^(.*?)(?:\s+(first|second))?$/i', trim($typed), $matches);

        return ['at' => $matches[1], 'occurrence' => isset($matches[2]) ? strtolower($matches[2]) : null];
    }

    private function find(string $id): RaceEvent
    {
        return (ctype_digit($id) ? RaceEvent::with('slots', 'classes')->find((int) $id) : null)
            ?? throw ValidationException::withMessages(['event' => 'Choose an event from the list.']);
    }

    private function row(array ...$components): array
    {
        return ['type' => 1, 'components' => $components];
    }

    private function link(string $label, string $url): array
    {
        return ['type' => 2, 'style' => 5, 'label' => $label, 'url' => $url];
    }
}
