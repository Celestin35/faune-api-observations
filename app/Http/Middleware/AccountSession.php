<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class AccountSession
{
    public const VERSION = 'account_session_version';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $user = $guard->user();
        if ($user !== null) {
            $session = $request->session();
            if ($guard->viaRemember() && ! $session->has(self::VERSION)) {
                $session->put(self::VERSION, $user->session_version);
                $session->put('account_remember', true);
            }

            if (! $user->canSignIn() || $session->get(self::VERSION) !== $user->session_version) {
                $guard->logoutCurrentDevice();
                $session->invalidate();
                $session->regenerateToken();
            }
        }

        return $next($request);
    }
}
