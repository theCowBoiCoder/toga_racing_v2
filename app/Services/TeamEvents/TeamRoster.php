<?php

namespace App\Services\TeamEvents;

use App\Models\RaceEvent;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Who is eligible to respond. Needs the bot's "Server Members" intent. When Discord
 * cannot supply the list the answer is null ("unknown"), never an empty team.
 */
class TeamRoster
{
    private const PAGE = 1000;

    private const CACHE_SECONDS = 300;

    public function __construct(private readonly DiscordApi $discord, private readonly TeamAccess $access) {}

    /** @return Collection<string, TeamMember>|null keyed by Discord ID */
    public function eligibleFor(RaceEvent $event, bool $fresh = false): ?Collection
    {
        return $this->members($fresh)
            ?->filter(fn (TeamMember $member) => $member->canRespondTo($event))
            ->sortBy(fn (TeamMember $member) => mb_strtolower($member->name));
    }

    /** @return Collection<string, TeamMember>|null everyone with a team role */
    public function members(bool $fresh = false): ?Collection
    {
        if (! $this->access->isConfigured()) {
            return null;
        }

        $key = 'team-roster:'.config('team_events.guild_id');
        $raw = $fresh ? null : Cache::get($key);
        if (! is_array($raw)) {
            try {
                $raw = $this->download();
            } catch (DiscordApiException $exception) {
                Log::warning('The team roster could not be loaded from Discord.', ['error' => $exception->getMessage()]);

                return null;
            }
            Cache::put($key, $raw, self::CACHE_SECONDS);
        }

        return collect($raw)
            ->map(fn (array $member) => new TeamMember($member['id'], $member['name'], $member['roles']))
            ->filter(fn (TeamMember $member) => $member->isDriver() || $member->isManager())
            ->keyBy('discordId');
    }

    /** @return list<array{id: string, name: string, roles: list<string>}> */
    private function download(): array
    {
        $members = [];
        $after = '0';
        do {
            $page = $this->discord->request('get', 'guilds/'.config('team_events.guild_id').'/members', ['limit' => self::PAGE, 'after' => $after]);
            foreach ($page as $entry) {
                $member = $this->access->fromMember($entry);
                if ($member && ! data_get($entry, 'user.bot')) {
                    $members[] = ['id' => $member->discordId, 'name' => $member->name, 'roles' => $member->roles];
                }
            }
            $after = (string) data_get(end($page) ?: [], 'user.id', '0');
        } while (count($page) === self::PAGE);

        return $members;
    }
}
