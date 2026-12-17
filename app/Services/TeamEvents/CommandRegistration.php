<?php

namespace App\Services\TeamEvents;

use App\Jobs\UpdateRaceEventCommand;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Support\Facades\Cache;

/** Keeps the choices Discord offers for /race-event matching the settings. Discord stores its own copy. */
class CommandRegistration
{
    private const OUTDATED = 'race-event-command-outdated';

    public function __construct(private readonly DiscordApi $discord, private readonly TeamAccess $access) {}

    public function isPossible(): bool
    {
        return $this->access->isConfigured() && config('services.discord.client_id');
    }

    /** True from a change until Discord accepts it. */
    public function isOutdated(): bool
    {
        return (bool) Cache::get(self::OUTDATED);
    }

    public function queue(): void
    {
        Cache::forever(self::OUTDATED, true);
        if ($this->isPossible()) {
            UpdateRaceEventCommand::dispatch();
        }
    }

    /** @throws DiscordApiException */
    public function register(): void
    {
        // Creating a command whose name exists updates it, and leaves the bot's other commands alone.
        $this->discord->request('post', 'applications/'.config('services.discord.client_id').'/guilds/'.config('team_events.guild_id').'/commands', ManagerCommands::definition());
        Cache::forget(self::OUTDATED);
    }
}
