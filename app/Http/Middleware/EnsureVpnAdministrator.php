<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureVpnAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        $digest = (string) config('biodiversity.vpn.admin_token_hash');

        if (! preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            return response()->json(['message' => 'L’accès administrateur VPN n’est pas configuré.'], 503)
                ->header('Cache-Control', 'private, no-store');
        }

        $token = $request->bearerToken();
        if (! $token || ! hash_equals($digest, hash('sha256', $token))) {
            return response()->json(['message' => 'Jeton administrateur invalide.'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
