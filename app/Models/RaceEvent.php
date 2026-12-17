<?php

namespace App\Models;

use App\Enums\PublishState;
use App\Enums\RaceEventStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class RaceEvent extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $attributes = ['status' => 'draft', 'poll_version' => 1];

    protected function casts(): array
    {
        return [
            'status' => RaceEventStatus::class,
            'publish_state' => PublishState::class,
            'response_deadline_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'duration_minutes' => 'integer',
            'required_drivers' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'line_up_version' => 'integer',
            'eligibility_recorded_at' => 'immutable_datetime',
            'thread_requested_at' => 'immutable_datetime',
            'thread_archived_at' => 'immutable_datetime',
            'poll_version' => 'integer',
            'content_version' => 'integer',
            'synced_version' => 'integer',
        ];
    }

    /**
     * Runs $callback in a transaction with the event row locked. Votes and every lifecycle
     * change go through this, so they cannot interleave.
     *
     * @template T
     *
     * @param  callable(self): T  $callback
     * @return T
     */
    public static function withLock(int $id, callable $callback): mixed
    {
        return DB::transaction(fn () => $callback(self::query()->lockForUpdate()->findOrFail($id)));
    }

    /** Published and not over: polls still open, and races still to come. Allows a day for finishing up. */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereIn('status', [RaceEventStatus::Open, RaceEventStatus::Closed])
            ->whereHas('slots', fn ($slots) => $slots->where('starts_at', '>=', now()->subDay()));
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

    public function confirmedSlot(): BelongsTo
    {
        return $this->belongsTo(RaceEventSlot::class, 'confirmed_slot_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RaceEventEntry::class)->orderBy('id');
    }

    public function selections(): HasMany
    {
        return $this->hasMany(RaceEventSelection::class)->orderBy('race_event_entry_id')->orderBy('role')->orderBy('discord_name');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(RaceEventParticipant::class);
    }

    public function audits(): HasMany
    {
        return $this->hasMany(RaceEventAudit::class)->latest('id');
    }

    public function notices(): HasMany
    {
        return $this->hasMany(RaceEventNotice::class);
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

    /** A draft can change only while no Discord message might already show its old details. */
    public function isEditable(): bool
    {
        return $this->isDraft() && ! $this->publish_state?->isInFlight();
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

    /** Whether this driver still has an upcoming date to answer. Saying "unavailable" is an answer. */
    public function isWaitingFor(string $discordId): bool
    {
        $upcoming = $this->slots()->where('starts_at', '>', now())->pluck('id');
        $answered = $this->responses()->valid()->where('discord_user_id', $discordId)->whereIn('race_event_slot_id', $upcoming)->count();

        return $upcoming->isNotEmpty() && (config('team_events.remind_partial') ? $answered < $upcoming->count() : $answered === 0);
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
