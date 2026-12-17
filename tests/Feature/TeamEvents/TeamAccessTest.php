<?php

namespace Tests\Feature\TeamEvents;

use App\Http\Middleware\EnsureTeamMember;
use App\Models\RaceResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class TeamAccessTest extends TeamEventsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['member', 'driver', 'manager'] as $role) {
            Route::middleware(['web', EnsureTeamMember::class.':'.$role])->get("/_test/{$role}", fn () => 'secret');
        }
    }

    #[DataProvider('accessMatrix')]
    public function test_roles_decide_access(string $user, int $member, int $driver, int $manager): void
    {
        $this->signedInAs($user)->get('/_test/member')->assertStatus($member);
        $this->signedInAs($user)->get('/_test/driver')->assertStatus($driver);
        $this->signedInAs($user)->get('/_test/manager')->assertStatus($manager);
    }

    public static function accessMatrix(): array
    {
        return [
            'manager' => ['1000', 200, 403, 200],
            'driver' => ['2000', 200, 200, 403],
            'someone with another role' => ['3000', 403, 403, 403],
            'not in the server' => ['4000', 403, 403, 403],
        ];
    }

    public function test_a_removed_role_takes_effect_on_the_next_request(): void
    {
        $this->signedInAs(self::DRIVER)->get('/_test/driver')->assertOk();
        $this->members[self::DRIVER] = [];
        $this->signedInAs(self::DRIVER)->get('/_test/driver')->assertForbidden();
    }

    public function test_access_fails_closed_when_discord_is_unavailable(): void
    {
        $this->discord = fn () => Http::response([], 500);
        $this->signedInAs(self::MANAGER)->get('/_test/manager')->assertStatus(503)->assertDontSee('secret');
        $this->discord = fn () => throw new ConnectionException('timeout');
        $this->signedInAs(self::MANAGER)->get('/_test/manager')->assertStatus(503);
    }

    public function test_access_fails_closed_when_configuration_is_missing(): void
    {
        foreach (['enabled' => false, 'guild_id' => '', 'manager_roles' => []] as $key => $value) {
            $original = config("team_events.{$key}");
            config()->set("team_events.{$key}", $value);
            $this->signedInAs(self::MANAGER)->get('/_test/manager')->assertNotFound();
            $this->assertStringContainsString('Only TOGA Racing team members', $this->press(self::MANAGER, 'race:x')->json('data.content'));
            config()->set("team_events.{$key}", $original);
        }
    }

    public function test_without_driver_roles_only_managers_have_access(): void
    {
        config()->set('team_events.driver_roles', []);
        $this->signedInAs(self::MANAGER)->get('/_test/manager')->assertOk();
        $this->signedInAs(self::DRIVER)->get('/_test/member')->assertForbidden();
        $this->assertDenied($this->press(self::DRIVER, 'race:x'));
    }

    public function test_signing_in_returns_to_the_page_that_was_requested(): void
    {
        $this->get('/_test/member?from=discord')->assertRedirect(route('team.sign-in'));
        $this->get(route('team.sign-in'))->assertOk()->assertSee('return=team');
        $this->get('/auth/discord?return=team');
        $this->discord = fn ($request) => str_contains($request->url(), 'oauth2/token') ? Http::response(['access_token' => 't'])
            : (str_contains($request->url(), 'users/@me') ? Http::response(['id' => '2000', 'username' => 'driver']) : null);

        $this->get('/auth/discord/callback?code=c&state='.session('discord_oauth_state'))->assertRedirect(url('/_test/member?from=discord'));
    }

    public function test_a_cancelled_sign_in_shows_the_error_instead_of_looping(): void
    {
        $this->withSession(['discord_return_route' => 'team', 'discord_oauth_state' => 's'])
            ->get('/auth/discord/callback?error=access_denied&state=s')
            ->assertRedirect(route('team.sign-in'))->assertSessionHasErrors('discord_auth');
    }

    public function test_an_unknown_return_value_is_not_followed(): void
    {
        $this->get('/auth/discord?return=https://evil.example');
        $this->assertSame('results', session('discord_return_route'));
    }

    public function test_interactions_require_a_valid_signature_the_right_server_and_a_team_role(): void
    {
        $this->interact(['type' => 3, 'data' => ['custom_id' => 'race:x']], self::DRIVER, signature: str_repeat('a', 128))->assertUnauthorized();
        $this->assertDenied($this->press(self::DRIVER, 'race:x', overrides: ['guild_id' => '901']));
        $this->assertDenied($this->press('3000', 'race:x'));
        $this->assertStringContainsString('no longer available', $this->press(self::DRIVER, 'race:x')->assertOk()->json('data.content'));
    }

    public function test_replayed_and_expired_interactions_are_refused(): void
    {
        $payload = ['type' => 3, 'id' => '123456789', 'data' => ['custom_id' => 'race:x']];
        $this->assertStringContainsString('no longer available', $this->interact($payload, self::DRIVER)->json('data.content'));
        $this->assertStringContainsString('already been received', $this->interact($payload, self::DRIVER)->json('data.content'));
        $this->assertStringContainsString('expired', $this->interact(['id' => '2'] + $payload, self::DRIVER, now()->subMinutes(6)->timestamp)->json('data.content'));
    }

    public function test_a_team_manager_role_does_not_grant_the_existing_admin_actions(): void
    {
        $result = RaceResult::create(['event_name' => 'Spa', 'simulator' => 'iRacing', 'split_number' => 1, 'starting_position' => 1, 'finishing_position' => 1, 'car_class' => 'GT3', 'team_members' => 'x', 'image_path' => 'x.png']);

        $this->assertStringContainsString('Only a TOGA Racing admin', $this->press(self::MANAGER, 'result_approve:'.$result->id)->json('data.content'));
        $this->assertSame('pending', $result->fresh()->status);
    }

    private function assertDenied($response): void
    {
        $this->assertStringContainsString('Only TOGA Racing team members', $response->assertOk()->json('data.content'));
        $this->assertDatabaseCount('discord_interaction_receipts', 0);
    }

    public function test_the_website_footer_links_to_the_team_pages_only_when_they_are_on(): void
    {
        foreach (['home', 'stint-planner'] as $page) {
            $this->get(route($page))->assertOk()->assertSee('Team login')->assertSee(route('team.events'));
        }
        $this->get(route('team.events'))->assertRedirect(route('team.sign-in'));

        config()->set('team_events.enabled', false);
        foreach (['home', 'stint-planner'] as $page) {
            $this->get(route($page))->assertOk()->assertDontSee('Team login');
        }
    }
}
