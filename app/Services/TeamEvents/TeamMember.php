<?php

namespace App\Services\TeamEvents;

use App\Models\RaceEvent;

/** A person in the team's Discord server, with the roles they hold right now. */
final readonly class TeamMember
{
    /** @param list<string> $roles */
    public function __construct(public string $discordId, public string $name, public array $roles) {}

    public function isManager(): bool
    {
        return $this->hasAny(array_column(config('team_events.manager_roles'), 'id'));
    }

    public function isDriver(): bool
    {
        return $this->hasAny(app(SimulatorSettings::class)->driverRoleIds());
    }

    public function canRespondTo(RaceEvent $event): bool
    {
        return $this->isDriver()
            && ($event->audience_role_id === null || in_array($event->audience_role_id, $this->roles, true));
    }

    public function actor(): Actor
    {
        return new Actor($this->discordId, $this->name);
    }

    /** @param list<string> $roleIds */
    private function hasAny(array $roleIds): bool
    {
        return array_intersect($roleIds, $this->roles) !== [];
    }
}
