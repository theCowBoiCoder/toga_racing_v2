<?php

namespace App\Services\TeamEvents;

use App\Services\Discord\InteractionReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Entry point for team-event interactions whose signature has been verified. Applies
 * the team's own role policy, which is separate from the server-admin gate used for
 * driver applications and race results.
 */
class TeamInteractions
{
    private const MAX_AGE_SECONDS = 300;

    private const COMPONENT = 3;

    public function __construct(
        private readonly TeamAccess $access,
        private readonly DriverPoll $driverPoll,
    ) {}

    public function handles(array $payload): bool
    {
        return ($payload['type'] ?? null) === self::COMPONENT
            && str_starts_with((string) data_get($payload, 'data.custom_id'), 'race:');
    }

    public function handle(array $payload, int $signedAt): JsonResponse
    {
        if (abs(now()->getTimestamp() - $signedAt) > self::MAX_AGE_SECONDS) {
            return InteractionReply::privately('That action has expired. Please try again.');
        }

        $member = $this->access->fromInteraction($payload);
        if (! $member || (! $member->isManager() && ! $member->isDriver())) {
            return InteractionReply::privately('Only TOGA Racing team members can use this.');
        }

        if (! $this->isFirstDelivery((string) ($payload['id'] ?? ''))) {
            return InteractionReply::privately('That action has already been received.');
        }

        return $this->dispatch($payload, $member);
    }

    private function dispatch(array $payload, TeamMember $member): JsonResponse
    {
        [, $action, $arguments] = array_pad(explode(':', (string) data_get($payload, 'data.custom_id'), 3), 3, '');

        return $this->driverPoll->handles($action)
            ? $this->driverPoll->handle($action, explode(':', $arguments), $payload, $member)
            : InteractionReply::privately('That control is no longer available.');
    }

    /** Each interaction is acted on once, however many times it is delivered. */
    private function isFirstDelivery(string $interactionId): bool
    {
        return ctype_digit($interactionId) && DB::table('discord_interaction_receipts')
            ->insertOrIgnore(['interaction_id' => $interactionId, 'received_at' => now()]) === 1;
    }
}
