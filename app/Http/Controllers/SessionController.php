<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AccountSession;
use App\Models\User;
use App\Services\Accounts\AccountManager;
use App\Services\Accounts\AccountRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class SessionController
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()?->profile()]);
    }

    public function register(Request $request, AccountManager $accounts): JsonResponse
    {
        AccountRules::normalizeUsername($request);
        $data = $request->validate([
            'username' => AccountRules::username(),
            'password' => [...AccountRules::password(), 'confirmed'],
        ]);
        $requiresApproval = (bool) config('accounts.require_approval');
        $user = new User(['username' => $data['username'], 'password' => Hash::make($data['password'])]);
        try {
            $user->forceFill([
                'role' => User::ROLE_USER,
                'approved_at' => $requiresApproval ? null : now(),
            ])->save();
            $accounts->audit('registered', $user->id);
        } catch (UniqueConstraintViolationException) {
            // Existing usernames receive the same public response.
        }

        return response()->json(['message' => $requiresApproval
            ? 'La demande a été reçue. Si le compte est créé, un administrateur doit l’approuver avant la connexion.'
            : 'La demande a été reçue. Vous pouvez essayer de vous connecter.'], 202);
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
