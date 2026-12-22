<?php

namespace App\Services\Discord;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The racing bot shares this site's Discord application. Discord sends every interaction
 * here, so those that are not ours are passed on, and the bot answers Discord itself.
 */
class RacingBot
{
    private const COMMAND = 2;

    private const COMPONENT = 3;

    private const OUR_COMPONENTS = '/^(race|driver_accept|result_approve):/';

    /** Expects interactions belonging to team events to have been handled already. */
    public function handles(array $payload): bool
    {
        if (! config('services.discord.racing_bot_url')) {
            return false;
        }

        return match ($payload['type'] ?? null) {
            self::COMMAND => true,
            self::COMPONENT => preg_match(self::OUR_COMPONENTS, (string) data_get($payload, 'data.custom_id')) !== 1,
            default => false,
        };
    }

    /** Sends the request unchanged, because the bot checks Discord's signature again. */
    public function forward(Request $request): bool
    {
        try {
            // Discord allows three seconds for the whole reply.
            Http::connectTimeout(1)->timeout(2)
                ->withHeaders([
                    'X-Signature-Ed25519' => (string) $request->header('X-Signature-Ed25519'),
                    'X-Signature-Timestamp' => (string) $request->header('X-Signature-Timestamp'),
                ])
                ->withBody($request->getContent(), 'application/json')
                ->post(config('services.discord.racing_bot_url'))
                ->throw();

            return true;
        } catch (Throwable $exception) {
            Log::error('A Discord interaction could not be passed to the racing bot.', ['error' => $exception->getMessage()]);

            return false;
        }
    }
}
