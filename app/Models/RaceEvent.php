<?php

namespace App\Models;

use App\Enums\RaceEventStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RaceEvent extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $attributes = ['status' => 'draft', 'poll_version' => 1];

    protected function casts(): array
    {
        return [
            'status' => RaceEventStatus::class,
            'response_deadline_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'duration_minutes' => 'integer',
            'required_drivers' => 'integer',
            'poll_version' => 'integer',
        ];
    }

    public function slots(): HasMany
    {
        return $this->hasMany(RaceEventSlot::class)->orderBy('starts_at');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(RaceEventClass::class)->orderBy('id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(RaceEventResponse::class);
    }

    public function isDraft(): bool
    {
        return $this->status === RaceEventStatus::Draft;
    }

    public function isOpen(): bool
    {
        return $this->status === RaceEventStatus::Open;
    }

    public function isCancelled(): bool
    {
        return $this->status === RaceEventStatus::Cancelled;
    }

    public function deadlineHasPassed(): bool
    {
        return $this->response_deadline_at !== null && now()->greaterThanOrEqualTo($this->response_deadline_at);
    }

    /** The stored status is not enough: the deadline applies even before the scheduler closes the poll. */
    public function acceptsResponses(): bool
    {
        return $this->isOpen() && ! $this->deadlineHasPassed();
    }

    public function local(CarbonInterface $instant): CarbonInterface
    {
        return $instant->setTimezone($this->timezone);
    }

    public function formatLocal(?CarbonInterface $instant): string
    {
        return $instant ? $this->local($instant)->format('D j M Y, H:i T') : 'None';
    }

    public function raceTypeLabel(): string
    {
        return config('team_events.race_types')[$this->race_type] ?? ucfirst($this->race_type);
    }
}
