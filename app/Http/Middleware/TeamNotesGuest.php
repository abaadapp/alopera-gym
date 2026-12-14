<?php

namespace App\Http\Middleware;

use App\Core\Tenancy\HomeGym;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The panel's /note opened by someone not signed in (owner's request, 2026-12-12): the board is open to anyone on the
 * website's domain, so she is sent there (302) rather than asked for a password. The managers' link on that page
 * («للإدارة: تغيير الحالات», /note?login=1) goes through the sign-in instead and comes back to the panel's board.
 * Signed-in staff, and every other /note route (the feed, the writes), are left to the panel's guards as before.
 */
class TeamNotesGuest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || ! $request->routeIs('club.team-notes.index') || $request->user('web') !== null) {
            return $next($request);
        }

        if (! $request->has('login') && ($gym = HomeGym::tenant()) !== null) {
            return redirect()->route('site.team-notes.index', ['club' => $gym->slug]);
        }

        $request->session()->put('url.intended', route('club.team-notes.index'));

        return redirect()->route('login');
    }
}
