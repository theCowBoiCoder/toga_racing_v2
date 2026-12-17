<?php

namespace App\Services\TeamEvents;

use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;

/**
 * Answers "who is this person in the team?" from Discord itself. Missing configuration grants nobody
 * access. Driver roles are not needed for that: without any, nobody is a driver, but managers can still
 * reach the page that sets them.
 */
class TeamAccess
{
    public function __construct(private readonly DiscordApi $discord) {}

    public function isConfigured(): bool
    {
        return config('team_events.enabled')
            && config('team_events.guild_id') !== ''
            && config('team_events.manager_roles') !== [];
    }

    /**
     * Looks up current membership and roles. Null means not in the server.
     *
     * @throws DiscordApiException when Discord cannot confirm either way; callers must deny access
     */
    public function find(string $discordId): ?TeamMember
    {
        if (! $this->isConfigured() || ! ctype_digit($discordId)) {
            return null;
        }

        try {
            $member = $this->discord->request('get', 'guilds/'.config('team_events.guild_id').'/members/'.$discordId);
        } catch (DiscordApiException $exception) {
            if ($exception->status === 404) {
                return null;
            }

            throw $exception;
        }

        return $this->fromMember($member);
    }

    /** The signed interaction payload carries the member's roles at the moment they acted. */
    public function fromInteraction(array $payload): ?TeamMember
    {
        if (! $this->isConfigured()
            || ! hash_equals(config('team_events.guild_id'), (string) ($payload['guild_id'] ?? ''))) {
            return null;
        }

        return $this->fromMember((array) ($payload['member'] ?? []));
    }

    public function fromMember(array $member): ?TeamMember
    {
        $id = (string) data_get($member, 'user.id', '');
        if (! ctype_digit($id)) {
            return null;
        }

        return new TeamMember(
            $id,
            (string) (data_get($member, 'nick') ?: data_get($member, 'user.global_name') ?: data_get($member, 'user.username') ?: 'Driver'),
            array_map(strval(...), (array) data_get($member, 'roles', [])),
        );
    }
}
