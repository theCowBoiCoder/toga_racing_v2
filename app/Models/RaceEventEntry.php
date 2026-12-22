<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One car the team is entering. */
class RaceEventEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['channel_requested_at' => 'immutable_datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(RaceEvent::class, 'race_event_id');
    }

    public function raceClass(): BelongsTo
    {
        return $this->belongsTo(RaceEventClass::class, 'race_event_class_id')->withTrashed();
    }

    public function selections(): HasMany
    {
        return $this->hasMany(RaceEventSelection::class);
    }

    public function title(): string
    {
        return ($this->number === null ? '' : "#{$this->number} ").$this->name;
    }

    public function label(): string
    {
        return "{$this->title()} ({$this->raceClass->name}".($this->car ? ", {$this->car}" : '').')';
    }
}
