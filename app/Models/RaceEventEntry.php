<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One car the team is entering. */
class RaceEventEntry extends Model
{
    protected $guarded = [];

    public function raceClass(): BelongsTo
    {
        return $this->belongsTo(RaceEventClass::class, 'race_event_class_id')->withTrashed();
    }

    public function selections(): HasMany
    {
        return $this->hasMany(RaceEventSelection::class);
    }

    public function label(): string
    {
        return "{$this->name} ({$this->raceClass->name}".($this->car ? ", {$this->car}" : '').')';
    }
}
