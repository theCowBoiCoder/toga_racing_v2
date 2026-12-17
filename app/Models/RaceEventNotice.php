<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RaceEventNotice extends Model
{
    protected $guarded = [];

    protected $attributes = ['state' => 'pending', 'may_use_channel' => false];

    protected function casts(): array
    {
        return ['may_use_channel' => 'boolean', 'sent_at' => 'immutable_datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(RaceEvent::class, 'race_event_id');
    }
}
