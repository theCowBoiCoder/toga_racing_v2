<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read these through SimulatorSettings, which falls back to the .env lists until something is saved. */
class RaceEventSimulator extends Model
{
    protected $guarded = [];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function isNamed(string $name): bool
    {
        return mb_strtolower($this->name) === mb_strtolower($name);
    }
}
