<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RaceEventAudit extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }
}
