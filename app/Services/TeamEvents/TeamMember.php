<?php

namespace App\Services\TeamEvents;

/** A person in the team's Discord server, with the roles they hold right now. */
final readonly class TeamMember
{
    /** @param list<string> $roles */
    public function __construct(public string $discordId, public string $name, public array $roles) {}

    public function isManager(): bool
    {
        return $this->hasAny(config('team_events.manager_roles'));
    }

    public function isDriver(): bool
    {
        return $this->hasAny(config('team_events.driver_roles'));
    }

    public function actor(): Actor
    {
        return new Actor($this->discordId, $this->name);
    }

    /** @param list<array{id: string, label: string}> $configured */
    private function hasAny(array $configured): bool
    {
        return array_intersect(array_column($configured, 'id'), $this->roles) !== [];
    }
}
