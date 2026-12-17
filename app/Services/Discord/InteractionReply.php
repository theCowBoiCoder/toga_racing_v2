<?php

namespace App\Services\Discord;

use Illuminate\Http\JsonResponse;

/** Builds the JSON bodies Discord expects in reply to an interaction. */
class InteractionReply
{
    private const EPHEMERAL = 64;

    /** @param array<string, mixed> $extra embeds and components */
    public static function privately(string $content, array $extra = []): JsonResponse
    {
        return response()->json([
            'type' => 4,
            'data' => ['content' => $content, 'flags' => self::EPHEMERAL, 'allowed_mentions' => ['parse' => []]] + $extra,
        ]);
    }

    /** Replaces the message the control belongs to. */
    public static function update(string $content, array $extra = []): JsonResponse
    {
        return response()->json([
            'type' => 7,
            'data' => ['content' => $content, 'allowed_mentions' => ['parse' => []]] + $extra + ['embeds' => [], 'components' => []],
        ]);
    }
}
