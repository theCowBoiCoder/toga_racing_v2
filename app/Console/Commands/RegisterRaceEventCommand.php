<?php

namespace App\Console\Commands;

use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\ManagerCommands;
use App\Services\TeamEvents\TeamAccess;
use Illuminate\Console\Command;

class RegisterRaceEventCommand extends Command
{
    protected $signature = 'race-events:register-command {--show : Print the definition without contacting Discord}';

    protected $description = 'Create or update the /race-event command in the configured Discord server';

    public function handle(DiscordApi $discord, TeamAccess $access): int
    {
        $definition = ManagerCommands::definition();
        if ($this->option('show')) {
            $this->line(json_encode($definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if (! $access->isConfigured() || ! config('services.discord.client_id')) {
            $this->error('Set DISCORD_CLIENT_ID and every team events setting first.');

            return self::FAILURE;
        }

        try {
            // Creating a command whose name exists updates it, and leaves the bot's other commands alone.
            $discord->request('post', 'applications/'.config('services.discord.client_id').'/guilds/'.config('team_events.guild_id').'/commands', $definition);
        } catch (DiscordApiException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('/'.ManagerCommands::NAME.' is registered.');

        return self::SUCCESS;
    }
}
