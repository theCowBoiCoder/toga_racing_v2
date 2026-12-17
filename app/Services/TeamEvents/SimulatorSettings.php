<?php

namespace App\Services\TeamEvents;

use App\Models\RaceEvent;
use App\Models\RaceEventSimulator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The simulators, and each one's driver role and channel. They come from the .env lists until a
 * manager first saves the simulators page, and from the database after that. Roles and channels in
 * .env that are not labelled with a simulator's name are shared, and always stay available.
 *
 * One instance lasts for one request or job.
 */
class SimulatorSettings
{
    /** The most choices Discord allows on a slash command option. */
    public const MAX_ACTIVE = 25;

    /** @var Collection<int, RaceEventSimulator>|null */
    private ?Collection $saved = null;

    /** @var list<string>|null */
    private ?array $currentAudiences = null;

    public function __construct(private readonly PollSync $sync) {}

    public function areSaved(): bool
    {
        return $this->saved()->isNotEmpty();
    }

    /** @return Collection<int, RaceEventSimulator> including those turned off */
    public function all(): Collection
    {
        return $this->areSaved() ? $this->saved() : $this->fromEnvironment();
    }

    public function find(string $name): ?RaceEventSimulator
    {
        return $this->all()->first(fn (RaceEventSimulator $simulator) => $simulator->isNamed($name));
    }

    /** @return list<string> simulators that can be chosen for a new event */
    public function activeNames(): array
    {
        return $this->all()->where('is_active', true)->pluck('name')->values()->all();
    }

    /** @return list<array{id: string, label: string}> channels a manager may choose */
    public function channels(): array
    {
        return $this->choices('channels', 'discord_channel_id');
    }

    /** @return list<array{id: string, label: string}> driver roles a manager may choose */
    public function driverRoles(): array
    {
        return $this->choices('driver_roles', 'driver_role_id');
    }

    /**
     * Every role that makes someone a driver. Turning a simulator off, or giving it another role,
     * must not shut drivers out of events they were already asked about.
     *
     * @return list<string>
     */
    public function driverRoleIds(): array
    {
        if (! $this->areSaved()) {
            return array_column(config('team_events.driver_roles'), 'id');
        }
        $this->currentAudiences ??= RaceEvent::current()->whereNotNull('audience_role_id')->distinct()->pluck('audience_role_id')->all();

        return collect($this->shared('driver_roles'))->pluck('id')
            ->concat($this->saved()->pluck('driver_role_id')->filter())
            ->concat($this->currentAudiences)->unique()->values()->all();
    }

    /**
     * The simulator's own channel and driver role, as columns on an event. Empty for one without either.
     *
     * @return array<string, string>
     */
    public function routing(string $name): array
    {
        $simulator = $this->find($name);

        return array_filter(['discord_channel_id' => $simulator?->discord_channel_id, 'audience_role_id' => $simulator?->driver_role_id]);
    }

    /** Where a slash command posts when no channel is given: never a simulator's own channel. */
    public function defaultChannelId(): ?string
    {
        return collect($this->shared('channels'))->first(fn (array $channel) => ! $this->isConfiguredSimulator($channel['label']))['id'] ?? null;
    }

    /**
     * Callers check authorisation, and that the role and channel exist in Discord.
     *
     * @param  string|null  $current  the name of the simulator to change, or null to add one
     * @param  array{name: string, is_active: bool, discord_channel_id: ?string, driver_role_id: ?string}  $values
     */
    public function save(?string $current, array $values, Actor $actor): RaceEventSimulator
    {
        $simulator = DB::transaction(function () use ($current, $values, $actor) {
            $this->copyFromEnvironment();
            $all = RaceEventSimulator::query()->orderBy('id')->lockForUpdate()->get();
            $simulator = $current === null
                ? new RaceEventSimulator(['original_name' => $values['name']])
                : $all->first(fn (RaceEventSimulator $simulator) => $simulator->isNamed($current))
                    ?? $this->refuse('That simulator has changed since this page was opened. Check it and try again.');

            $others = $all->reject(fn (RaceEventSimulator $other) => $other->is($simulator));
            if ($others->contains(fn (RaceEventSimulator $other) => $other->isNamed($values['name']))) {
                $this->refuse("There is already a simulator called {$values['name']}.");
            }
            if ($values['is_active'] && $others->where('is_active', true)->count() >= self::MAX_ACTIVE) {
                $this->refuse('Only '.self::MAX_ACTIVE.' simulators can be on at once. Turn one off first.');
            }

            $previousName = $simulator->name;
            $simulator->fill($values + ['updated_by_discord_id' => $actor->discordId, 'updated_by_name' => mb_substr($actor->name, 0, 120)])->save();
            if ($previousName !== null && $previousName !== $simulator->name) {
                $this->renameOnEvents($previousName, $simulator->name);
            }

            return $simulator;
        });
        $this->saved = $this->currentAudiences = null;
        Log::info('Simulator settings saved.', ['by_discord_id' => $actor->discordId, 'was' => $current] + $values);

        return $simulator;
    }

    /** The first save takes over every simulator, so that changing one does not lose the others. */
    private function copyFromEnvironment(): void
    {
        if (RaceEventSimulator::query()->lockForUpdate()->exists()) {
            return;
        }
        // Another manager may be making the first save at the same moment.
        RaceEventSimulator::insertOrIgnore($this->fromEnvironment()
            ->map(fn (RaceEventSimulator $simulator) => $simulator->getAttributes() + ['created_at' => now(), 'updated_at' => now()])->all());
    }

    private function renameOnEvents(string $from, string $to): void
    {
        RaceEvent::where('simulator', $from)->update(['simulator' => $to]);
        RaceEvent::current()->where('simulator', $to)->get()->each(fn (RaceEvent $event) => $this->sync->queue($event));
    }

    /** @return Collection<int, RaceEventSimulator> */
    private function saved(): Collection
    {
        return $this->saved ??= RaceEventSimulator::orderBy('id')->get();
    }

    /** @return Collection<int, RaceEventSimulator> */
    private function fromEnvironment(): Collection
    {
        return collect(config('team_events.simulators'))->map(fn (string $name) => new RaceEventSimulator([
            'name' => $name,
            'original_name' => $name,
            'discord_channel_id' => $this->labelled('channels', $name),
            'driver_role_id' => $this->labelled('driver_roles', $name),
        ]));
    }

    private function labelled(string $list, string $name): ?string
    {
        return collect(config("team_events.{$list}"))->first(fn (array $item) => mb_strtolower($item['label']) === mb_strtolower($name))['id'] ?? null;
    }

    private function isConfiguredSimulator(string $label): bool
    {
        return in_array(mb_strtolower($label), array_map(mb_strtolower(...), config('team_events.simulators')), true);
    }

    /** @return list<array{id: string, label: string}> */
    private function choices(string $list, string $column): array
    {
        if (! $this->areSaved()) {
            return config("team_events.{$list}");
        }

        return collect($this->shared($list))
            ->concat($this->saved()->where('is_active', true)->whereNotNull($column)->groupBy($column)
                ->map(fn (Collection $simulators, int|string $id) => ['id' => (string) $id, 'label' => $simulators->pluck('name')->implode(', ')]))
            ->unique('id')->values()->all();
    }

    /** @return list<array{id: string, label: string}> everything in the .env list that no simulator took */
    private function shared(string $list): array
    {
        $taken = array_map(fn (string $name) => $this->labelled($list, $name), config('team_events.simulators'));

        return array_values(array_filter(config("team_events.{$list}"), fn (array $item) => ! in_array($item['id'], $taken, true)));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['name' => $message]);
    }
}
