<?php

namespace App\Services\TeamEvents;

use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/** The server's roles and channels by name. Null means Discord could not say, which is not the same as none. */
class DiscordDirectory
{
    /** Text and announcement channels: the kinds a poll can be posted to. */
    private const POSTABLE = [0, 5];

    public function __construct(private readonly DiscordApi $discord) {}

    /** @return array<string, string>|null names by ID, in Discord's order */
    public function roles(): ?array
    {
        return $this->load('roles')
            // "@everyone" shares the server's ID. Managed roles belong to bots and cannot be given to drivers.
            ?->reject(fn (array $role) => $role['id'] === config('team_events.guild_id') || ($role['managed'] ?? false))
            ->sortByDesc('position')->mapWithKeys(fn (array $role) => [$role['id'] => '@'.$role['name']])->all();
    }

    /** @return array<string, string>|null names by ID, in Discord's order */
    public function channels(): ?array
    {
        $all = $this->load('channels')?->keyBy('id');
        $category = fn (array $channel) => $all->get($channel['parent_id'] ?? '');

        return $all?->whereIn('type', self::POSTABLE)
            ->sortBy(fn (array $channel) => [$category($channel)['position'] ?? -1, $channel['position'] ?? 0])
            ->mapWithKeys(fn (array $channel) => [$channel['id'] => '#'.$channel['name'].(($parent = $category($channel)) ? " ({$parent['name']})" : '')])->all();
    }

    private function load(string $list): ?Collection
    {
        try {
            $items = $this->discord->request('get', 'guilds/'.config('team_events.guild_id').'/'.$list);
        } catch (DiscordApiException $exception) {
            Log::warning("The Discord {$list} could not be loaded.", ['error' => $exception->getMessage()]);

            return null;
        }

        return collect($items)->filter(fn ($item) => is_array($item) && isset($item['id'], $item['name']));
    }
}
