<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AccountSession;
use App\Services\Accounts\AccountManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class SessionController
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()?->profile()]);
    }

    public function login(Request $request, AccountManager $accounts): JsonResponse
    {
        // Login must never replace a different account in an authenticated session.
        abort_if($request->user() !== null, 409);
        $data = $request->validate([
            'username' => ['required', 'string', 'max:40'],
            'password' => ['required', 'string', 'max:128'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $guard = Auth::guard('web');
        $remember = $request->boolean('remember');
        $authenticated = DB::transaction(fn () => $guard->attempt([
            'username' => strtolower(trim($data['username'])),
            'password' => $data['password'],
            'is_active' => true,
            fn ($query) => $query->whereNotNull('approved_at')->lockForUpdate(),
        ], $remember));

        if (! $authenticated) {
            $accounts->audit('login_failed', null);

            return response()->json(['message' => 'Connexion impossible avec ces identifiants.'], 401);
        }

        $user = $guard->user();
        $request->session()->regenerate();
        $request->session()->put([
            AccountSession::VERSION => $user->session_version,
            'account_remember' => $remember,
        ]);
        $accounts->audit('login', $user->id);

        return response()->json(['user' => $user->profile()]);
    }

    public function logout(Request $request, AccountManager $accounts): JsonResponse
    {
        $id = $request->user()->id;
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $accounts->audit('logout', $id);

        return response()->json(null, 204);
    }
}
