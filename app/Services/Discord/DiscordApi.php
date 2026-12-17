<?php

namespace App\Services\Discord;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Bot-authenticated Discord REST calls that fail loudly, and say whether the request may have taken effect. */
class DiscordApi
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<mixed>
     *
     * @throws DiscordApiException
     */
    public function request(string $method, string $path, array $payload = []): array
    {
        $token = config('services.discord.bot_token');
        if (! $token) {
            throw new DiscordApiException('The Discord bot token is not configured.', 0);
        }

        try {
            $response = Http::withToken($token, 'Bot')->timeout(8)->acceptJson()
                ->{$method}('https://discord.com/api/v10/'.ltrim($path, '/'), $payload);
        } catch (ConnectionException $exception) {
            throw new DiscordApiException('Discord could not be reached.', 0, outcomeUnknown: true, previous: $exception);
        }

        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $detail = mb_substr((string) ($response->json('message') ?: 'no details'), 0, 200);

        throw new DiscordApiException(
            "Discord returned HTTP {$response->status()}: {$detail}",
            $response->status(),
            outcomeUnknown: $response->serverError(),
            retryAfter: $response->status() === 429
                ? (int) ceil((float) ($response->json('retry_after') ?? $response->header('Retry-After') ?: 5))
                : null,
        );
    }
}
