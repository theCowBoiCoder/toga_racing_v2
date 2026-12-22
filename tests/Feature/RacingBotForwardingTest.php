<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RacingBotForwardingTest extends TestCase
{
    private const URL = 'http://127.0.0.1:3021/interactions';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.discord.racing_bot_url', self::URL);
        Http::preventStrayRequests();
    }

    public static function racingInteractions(): array
    {
        return [
            'command' => [['type' => 2, 'data' => ['name' => 'link']]],
            'page button' => [['type' => 3, 'data' => ['custom_id' => 'schedule_next_0']]],
        ];
    }

    #[DataProvider('racingInteractions')]
    public function test_racing_interactions_are_passed_on_exactly_as_signed(array $payload): void
    {
        Http::fake([self::URL => Http::response('', 202)]);

        $response = $this->interact($payload)->assertStatus(202);

        $this->assertSame('', $response->getContent());
        Http::assertSent(fn (Request $request) => $request->body() === json_encode($payload)
            && strlen($request->header('X-Signature-Ed25519')[0]) === 128
            && $request->header('X-Signature-Timestamp')[0] !== '');
    }

    public function test_the_member_is_told_when_the_bot_is_down(): void
    {
        Http::fake([self::URL => Http::failedConnection()]);

        $this->interact(['type' => 2, 'data' => ['name' => 'link']])->assertOk()
            ->assertJsonPath('data.content', 'The racing bot is not responding. Please try again in a few minutes.')
            ->assertJsonPath('data.flags', 64);
    }

    public function test_the_sites_own_interactions_are_not_passed_on(): void
    {
        Http::fake();

        $this->interact(['type' => 1])->assertOk()->assertExactJson(['type' => 1]);
        $this->interact(['type' => 2, 'data' => ['name' => 'race-event']])->assertOk();
        foreach (['race:x:1', 'driver_accept:1', 'result_approve:1'] as $customId) {
            $this->interact(['type' => 3, 'data' => ['custom_id' => $customId]])->assertOk();
        }

        Http::assertNothingSent();
    }

    public function test_unsigned_requests_are_not_passed_on(): void
    {
        Http::fake();

        $this->postJson('/discord/interactions', ['type' => 2, 'data' => ['name' => 'link']])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_nothing_is_passed_on_without_a_bot_address(): void
    {
        config()->set('services.discord.racing_bot_url', null);
        Http::fake();

        $this->interact(['type' => 2, 'data' => ['name' => 'link']])->assertOk()
            ->assertJsonPath('data.content', 'Unsupported Discord interaction.');

        Http::assertNothingSent();
    }

    private function interact(array $payload): TestResponse
    {
        $keyPair = sodium_crypto_sign_keypair();
        config()->set('services.discord.public_key', bin2hex(sodium_crypto_sign_publickey($keyPair)));
        $timestamp = (string) now()->timestamp;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/discord/interactions', server: [
            'HTTP_X_SIGNATURE_ED25519' => bin2hex(sodium_crypto_sign_detached($timestamp.$body, sodium_crypto_sign_secretkey($keyPair))),
            'HTTP_X_SIGNATURE_TIMESTAMP' => $timestamp,
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);
    }
}
