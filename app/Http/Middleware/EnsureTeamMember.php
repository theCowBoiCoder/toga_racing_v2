<?php

namespace App\Http\Middleware;

use App\Services\Discord\DiscordApiException;
use App\Services\TeamEvents\TeamAccess;
use App\Services\TeamEvents\TeamMember;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards team pages. The signed-in Discord user's roles are checked with Discord on
 * every request, so losing a role takes effect immediately.
 */
class EnsureTeamMember
{
    public function __construct(private readonly TeamAccess $access) {}

    /** @param 'member'|'driver'|'manager' $required */
    public function handle(Request $request, Closure $next, string $required = 'member'): Response
    {
        abort_unless($this->access->isConfigured(), 404);

        $discordId = (string) $request->session()->get('discord_user.id', '');
        if ($discordId === '') {
            if ($request->isMethod('get')) {
                $request->session()->put('team_return_path', '/'.ltrim($request->getRequestUri(), '/'));
            }

            return redirect()->route('team.sign-in');
        }

        try {
            $member = $this->access->find($discordId);
        } catch (DiscordApiException $exception) {
            Log::warning('Team membership could not be verified.', ['error' => $exception->getMessage()]);
            abort(503, 'Your team membership could not be checked with Discord. Please try again shortly.');
        }

        abort_unless($member && $this->allows($member, $required), 403, 'Your Discord account does not have the team role needed for this page.');

        $request->attributes->set('team_member', $member);
        view()->share('teamMember', $member);

        return tap($next($request), fn (Response $response) => $response->headers->set('Cache-Control', 'no-store, private'));
    }

    private function allows(TeamMember $member, string $required): bool
    {
        return match ($required) {
            'manager' => $member->isManager(),
            'driver' => $member->isDriver(),
            'member' => $member->isManager() || $member->isDriver(),
        };
    }
}
