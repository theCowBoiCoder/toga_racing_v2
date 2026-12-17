<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A manager's decision about a driver. Separate from what the driver said about their availability. */
class RaceEventSelection extends Model
{
    public const DRIVER = 'driver';

    public const RESERVE = 'reserve';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(RaceEventEntry::class, 'race_event_entry_id');
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('removed_at')->whereNull('withdrawn_at');
    }

    public function isActive(): bool
    {
        return $this->removed_at === null && $this->withdrawn_at === null;
    }

    /** The form value for this driver's place, or '' when they are not in the line-up. */
    public function place(): string
    {
        return $this->isActive() ? $this->role.($this->race_event_entry_id ? ":{$this->race_event_entry_id}" : '') : '';
    }

    public function describe(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'Withdrew',
            $this->removed_at !== null => 'Removed',
            $this->role === self::RESERVE => 'Reserve'.($this->entry ? " for {$this->entry->label()}" : ''),
            default => "Driver in {$this->entry->label()}",
        };
    }
}
