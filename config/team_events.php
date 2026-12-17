<?php

return [

    'simulators' => ['iRacing', 'Le Mans Ultimate', 'Assetto Corsa Competizione'],

    'race_types' => ['sprint' => 'Sprint', 'endurance' => 'Endurance', 'championship' => 'Championship'],

    'default_timezone' => 'Europe/London',

    // Bounded so every poll fits in one Discord message and select menu.
    'max_slots' => 10,
    'max_classes' => 10,

];
