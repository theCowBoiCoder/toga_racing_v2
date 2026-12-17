<?php

namespace App\Services\TeamEvents;

use App\Enums\Availability;
use App\Models\RaceEventResponse;
use App\Models\RaceEventSlot;
use Illuminate\Support\Collection;

/** Latest valid answers for one date. */
final readonly class SlotSummary
{
    /**
     * @param  Collection<int, RaceEventResponse>  $responses
     * @param  Collection<string, TeamMember>|null  $missing  eligible drivers who have not answered; null when the roster is unknown
     */
    public function __construct(public RaceEventSlot $slot, public Collection $responses, public ?Collection $missing) {}

    public function count(Availability $status): int
    {
        return $this->with($status)->count();
    }

    /** @return Collection<int, RaceEventResponse> */
    public function with(Availability $status): Collection
    {
        return $this->responses->filter(fn (RaceEventResponse $response) => $response->status === $status)
            ->sortBy(fn (RaceEventResponse $response) => mb_strtolower($response->discord_name))->values();
    }

    /** Drivers with this status who would race the class. A driver counts once in every class they picked. */
    public function classCount(int $classId, Availability $status): int
    {
        return $this->with($status)->filter(fn (RaceEventResponse $response) => $response->classes->contains('id', $classId))->count();
    }
}
