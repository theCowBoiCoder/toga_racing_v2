<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RaceEventParticipant extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['was_eligible' => 'boolean', 'attended' => 'boolean', 'attendance_at' => 'immutable_datetime'];
    }
}
