<?php

namespace Database\Factories;

use App\Enums\RaceEventStatus;
use App\Models\RaceEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RaceEvent> */
class RaceEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => '6 Hours of Spa',
            'simulator' => 'iRacing',
            'race_type' => 'endurance',
            'track' => 'Spa-Francorchamps',
            'duration_minutes' => 360,
            'timezone' => 'Europe/London',
            'response_deadline_at' => now()->addDays(5)->startOfHour(),
            'required_drivers' => 2,
            'discord_channel_id' => '600',
            'created_by_discord_id' => '1000',
            'created_by_discord_name' => 'Manager',
        ];
    }

    /** Two slots and two classes unless the test adds its own. */
    public function configure(): static
    {
        return $this->afterCreating(function (RaceEvent $event) {
            $event->slots()->create(['starts_at' => now()->addDays(7)->startOfHour()]);
            $event->slots()->create(['starts_at' => now()->addDays(8)->startOfHour()]);
            $event->classes()->create(['name' => 'GT3']);
            $event->classes()->create(['name' => 'LMP2']);
        });
    }

    public function open(): static
    {
        return $this->state(['status' => RaceEventStatus::Open, 'opened_at' => now()]);
    }
}
