<?php

namespace App\Console\Commands;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\CommandRegistration;
use App\Services\TeamEvents\ManagerCommands;
use Illuminate\Console\Command;

class RegisterRaceEventCommand extends Command
{
    protected $signature = 'race-events:register-command {--show : Print the definition without contacting Discord}';

    protected $description = 'Create or update the /race-event command in the configured Discord server';

    public function handle(CommandRegistration $command): int
    {
        if ($this->option('show')) {
            $this->line(json_encode(ManagerCommands::definition(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if (! $command->isPossible()) {
            $this->error('Set DISCORD_CLIENT_ID and the server and manager role settings first.');

            return self::FAILURE;
        }

        try {
            $command->register();
        } catch (DiscordApiException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('/'.ManagerCommands::NAME.' is registered.');

        return self::SUCCESS;
    }
}
