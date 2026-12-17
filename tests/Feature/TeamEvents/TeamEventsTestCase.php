<?php

namespace Tests\Feature\TeamEvents;

use App\Services\TeamEvents\TeamMember;
use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A configured team with a fake Discord server whose membership each test can change. */
abstract class TeamEventsTestCase extends TestCase
{
    use RefreshDatabase;

    protected const GUILD = '900';

    protected const MANAGER_ROLE = '700';

    protected const DRIVER_ROLE = '800';

    protected const ENDURANCE_ROLE = '801';

    protected const MANAGER = '1000';

    protected const DRIVER = '2000';

    /** @var array<string, list<string>> Discord user ID => roles */
    protected array $members = [
        self::MANAGER => [self::MANAGER_ROLE],
        self::DRIVER => [self::DRIVER_ROLE],
        '2001' => [self::DRIVER_ROLE, self::ENDURANCE_ROLE],
        '3000' => ['999'],
    ];

    /** Overrides the fake Discord API; return null to fall through to the default behaviour. */
    protected ?Closure $discord = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-01 12:00:00');
        $this->withoutMiddleware(PreventRequestForgery::class);
        config()->set('services.discord.bot_token', 'bot-token');
        config()->set('services.discord.client_id', '555');
        config()->set('services.discord.client_secret', 'secret');
        config()->set('team_events.enabled', true);
        config()->set('team_events.publishing_enabled', true);
        config()->set('team_events.queue_connection', 'sync');
        config()->set('team_events.guild_id', self::GUILD);
        config()->set('team_events.manager_roles', [['id' => self::MANAGER_ROLE, 'label' => 'Managers']]);
        config()->set('team_events.channels', [['id' => '600', 'label' => 'Race polls']]);
        config()->set('team_events.driver_roles', [
            ['id' => self::DRIVER_ROLE, 'label' => 'Drivers'],
            ['id' => self::ENDURANCE_ROLE, 'label' => 'Endurance'],
        ]);

        Http::fake(fn (Request $request) => ($this->discord ? ($this->discord)($request) : null) ?? $this->fakeDiscord($request));
    }

    protected function fakeDiscord(Request $request)
    {
        $path = str_replace('https://discord.com/api/v10/', '', strtok($request->url(), '?'));

        if (preg_match('#^guilds/900/members/(\d+)$#', $path, $matches)) {
            return isset($this->members[$matches[1]])
                ? Http::response($this->memberPayload($matches[1]))
                : Http::response(['message' => 'Unknown Member'], 404);
        }
        if ($path === 'guilds/900/members') {
            return Http::response(array_map($this->memberPayload(...), array_map(strval(...), array_keys($this->members))));
        }

        return Http::response(['id' => '5000']);
    }

    protected function memberPayload(string $id): array
    {
        return ['user' => ['id' => $id, 'username' => "user{$id}"], 'nick' => "Member {$id}", 'roles' => $this->members[$id]];
    }

    protected function signedInAs(string $id): static
    {
        return $this->withSession(['discord_user' => ['id' => $id, 'username' => "user{$id}", 'display_name' => "Member {$id}"]]);
    }

    protected function member(string $id): TeamMember
    {
        return new TeamMember($id, "Member {$id}", $this->members[$id]);
    }

    /** Sends a signed component interaction. A null $id generates the snowflake for the current time. */
    protected function press(string $userId, string $customId, array $data = [], array $overrides = []): TestResponse
    {
        return $this->interact($overrides + ['type' => 3, 'data' => ['custom_id' => $customId] + $data], $userId);
    }

    protected function interact(array $payload, string $userId, ?int $signedAt = null, ?string $signature = null): TestResponse
    {
        static $sequence = 0;
        $payload += [
            'id' => (string) ((((int) now()->getTimestampMs() - 1420070400000) << 22) + ++$sequence),
            'application_id' => '555',
            'token' => 'interaction-token',
            'guild_id' => self::GUILD,
            'channel_id' => '600',
            'member' => $this->memberPayload($userId) + ['permissions' => '0'],
        ];
        $keys = sodium_crypto_sign_keypair();
        config()->set('services.discord.public_key', bin2hex(sodium_crypto_sign_publickey($keys)));
        $timestamp = (string) ($signedAt ?? now()->timestamp);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/discord/interactions', [], [], [], [
            'HTTP_X_SIGNATURE_ED25519' => $signature ?? bin2hex(sodium_crypto_sign_detached($timestamp.$body, sodium_crypto_sign_secretkey($keys))),
            'HTTP_X_SIGNATURE_TIMESTAMP' => $timestamp,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    /** @return list<Request> */
    protected function discordCalls(string $method, string $pathPattern): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === $method
            && preg_match($pathPattern, $request->url()))->map(fn (array $pair) => $pair[0])->values()->all();
    }
}
