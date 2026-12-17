<?php

// "123456:Endurance drivers, 789012" => [['id' => '123456', 'label' => 'Endurance drivers'], ['id' => '789012', 'label' => '789012']]
$ids = fn (string $variable): array => collect(explode(',', (string) env($variable, '')))
    ->map(fn (string $item) => array_map(trim(...), explode(':', $item, 2)))
    ->filter(fn (array $item) => ctype_digit($item[0]))
    ->map(fn (array $item) => ['id' => $item[0], 'label' => ($item[1] ?? '') ?: $item[0]])
    ->values()->all();

return [

    // Off by default: every team page, command and poll control is unavailable until this is on.
    'enabled' => (bool) env('TEAM_EVENTS_ENABLED', false),

    // A second switch for anything posted to Discord, so drafts can be tried without reaching drivers.
    'publishing_enabled' => (bool) env('TEAM_EVENTS_PUBLISHING_ENABLED', false),

    // Jobs run on the "discord" queue of this connection.
    'queue_connection' => env('TEAM_EVENTS_QUEUE_CONNECTION', 'database'),

    // Discord server and roles. Anything missing means nobody has access.
    'guild_id' => (string) env('DISCORD_GUILD_ID', ''),
    'manager_roles' => $ids('DISCORD_EVENT_MANAGER_ROLE_IDS'),
    'driver_roles' => $ids('DISCORD_DRIVER_ROLE_IDS'),

    // Channels a manager may publish polls to.
    'channels' => $ids('DISCORD_EVENT_CHANNEL_IDS'),

    'simulators' => ['iRacing', 'Le Mans Ultimate', 'Assetto Corsa Competizione'],

    'race_types' => ['sprint' => 'Sprint', 'endurance' => 'Endurance', 'championship' => 'Championship'],

    'default_timezone' => 'Europe/London',

    // Bounded so every poll fits in one Discord message and select menu.
    'max_slots' => 10,
    'max_classes' => 10,

];
