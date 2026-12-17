<?php

namespace App\Models;

use App\Enums\Availability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class RaceEventResponse extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => Availability::class,
            'acted_at_ms' => 'integer',
            'invalidated_at' => 'immutable_datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(RaceEvent::class, 'race_event_id');
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(RaceEventSlot::class, 'race_event_slot_id')->withTrashed();
    }

    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(RaceEventClass::class, 'race_event_response_classes');
    }

    /** Responses that still count: not set aside by a material change to the event. */
    public function scopeValid(Builder $query): void
    {
        $query->whereNull('invalidated_at')
            ->whereIn('race_event_slot_id', RaceEventSlot::query()->select('id'));
    }
}
