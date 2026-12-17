<?php

namespace App\Http\Controllers;

use App\Services\TeamEvents\CommandRegistration;
use App\Services\TeamEvents\DiscordDirectory;
use App\Services\TeamEvents\ManagerCommands;
use App\Services\TeamEvents\SimulatorSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Manager-only. Access is enforced by the `team:manager` middleware. */
class SimulatorController extends Controller
{
    public function __construct(
        private readonly DiscordDirectory $directory,
        private readonly CommandRegistration $command,
    ) {}

    public function index(SimulatorSettings $settings): View
    {
        return view('team.manage.simulators', [
            'simulators' => $settings->all(),
            'areSaved' => $settings->areSaved(),
            'roles' => $this->directory->roles(),
            'channels' => $this->directory->channels(),
            'commandOutdated' => $this->command->isOutdated(),
        ]);
    }

    public function save(Request $request, SimulatorSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'current' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:40'],
            'is_active' => ['required', 'boolean'],
            'driver_role_id' => ['nullable', 'string', 'max:32'],
            'discord_channel_id' => ['nullable', 'string', 'max:32'],
        ]);
        $current = $data['current'] ?? null;
        $existing = $current === null ? null : $settings->find($current);
        $before = ManagerCommands::definition();

        $simulator = $settings->save($current, [
            'name' => $data['name'],
            'is_active' => (bool) $data['is_active'],
            'driver_role_id' => $this->chosen($data, 'driver_role_id', $existing?->driver_role_id, $this->directory->roles(...), 'driver role'),
            'discord_channel_id' => $this->chosen($data, 'discord_channel_id', $existing?->discord_channel_id, $this->directory->channels(...), 'poll channel'),
        ], $request->attributes->get('team_member')->actor());

        if (ManagerCommands::definition() !== $before) {
            $this->command->queue();
        }

        return redirect()->route('team.manage.simulators')->with('team_status', "{$simulator->name} saved.");
    }

    public function updateCommand(): RedirectResponse
    {
        if (! $this->command->isPossible()) {
            throw ValidationException::withMessages(['command' => 'DISCORD_CLIENT_ID is not set on the server, so the command cannot be updated.']);
        }
        $this->command->queue();

        return redirect()->route('team.manage.simulators')->with('team_status', 'Updating the /race-event menus in Discord.');
    }

    /**
     * Something new must be in Discord's own list. Keeping or clearing a value needs no answer from
     * Discord, and a field that was not sent (its list could not be shown) stays as it is.
     *
     * @param  callable(): ?array<string, string>  $options
     */
    private function chosen(array $data, string $field, ?string $existing, callable $options, string $label): ?string
    {
        $chosen = array_key_exists($field, $data) ? $data[$field] : $existing;
        if ($chosen === null || $chosen === $existing) {
            return $chosen;
        }
        $available = $options();
        if ($available === null || ! isset($available[$chosen])) {
            throw ValidationException::withMessages([$field => $available === null
                ? "Discord could not confirm the {$label}, so nothing was saved. Try again shortly."
                : "Choose a {$label} from the list."]);
        }

        return $chosen;
    }
}
