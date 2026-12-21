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
use Illuminate\Validation\ValidationException;

final class AccountController
{
    public function update(Request $request, AccountManager $accounts): JsonResponse
    {
        AccountRules::normalizeUsername($request);
        $data = $request->validate([
            'username' => ['sometimes', ...AccountRules::username()],
            'map_background' => ['sometimes', 'required', 'in:standard,relief'],
        ]);
        $user = $request->user();
        try {
            $changedUsername = isset($data['username']) && $data['username'] !== $user->username;
            $user->forceFill($data)->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => 'Ce nom d’utilisateur est indisponible.']);
        }

        if ($changedUsername) {
            $accounts->audit('username_changed', $user->id);
        }

        return response()->json(['user' => $user->profile()]);
    }

    public function changePassword(Request $request, AccountManager $accounts): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:128'],
            'password' => [...AccountRules::password(), 'confirmed', 'different:current_password'],
        ]);
        $user = $this->revoke($request, $accounts, $data['current_password'], $data['password']);
        $accounts->audit('password_changed', $user->id);

        return response()->json(['user' => $user->profile()]);
    }

    public function revokeOthers(Request $request, AccountManager $accounts): JsonResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:128']]);
        $user = $this->revoke($request, $accounts, $data['current_password']);
        $accounts->audit('other_sessions_revoked', $user->id);

        return response()->json(null, 204);
    }

    private function revoke(Request $request, AccountManager $accounts, string $current, ?string $password = null): User
    {
        $session = $request->session();
        $user = DB::transaction(function () use ($request, $accounts, $session, $current, $password): User {
            $user = User::query()->lockForUpdate()->find($request->user()->id);
            abort_unless($user?->canSignIn() && $user->session_version === $session->get(AccountSession::VERSION), 401);
            if (! Hash::check($current, $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'Le mot de passe actuel est incorrect.']);
            }
            if ($password !== null) {
                $user->forceFill(['password' => $password, 'must_change_password' => false]);
            }
            $accounts->revokeSessions($user, $session->getId());

            return $user;
        });
        Auth::guard('web')->login($user, $session->get('account_remember', false));
        $session->put(AccountSession::VERSION, $user->session_version);

        return $user;
    }
}
