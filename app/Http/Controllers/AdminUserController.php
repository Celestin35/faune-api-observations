<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Accounts\AccountManager;
use App\Services\Accounts\AccountRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdminUserController
{
    public function index(): JsonResponse
    {
        return response()->json(User::query()->orderBy('id')->paginate(25, [
            'id', 'username', 'role', 'is_active', 'approved_at', 'must_change_password', 'created_at',
        ]));
    }

    public function store(Request $request, AccountManager $accounts): JsonResponse
    {
        AccountRules::normalizeUsername($request);
        $data = $request->validate(['username' => AccountRules::username()]);
        $actorId = $request->user()->id;
        $password = Str::random(32);
        try {
            $user = $accounts->administer($actorId, function () use ($data, $password): User {
                $user = new User(['username' => $data['username'], 'password' => $password]);
                $user->forceFill(['approved_at' => now(), 'must_change_password' => true])->save();

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => 'Ce nom d’utilisateur est indisponible.']);
        }
        $accounts->audit('admin_created_user', $actorId, $user->id);

        return response()->json(['temporary_password' => $password], 201);
    }

    public function update(Request $request, int $user, AccountManager $accounts): JsonResponse
    {
        $data = $request->validate([
            'role' => ['sometimes', 'required', 'in:user,admin'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'approve' => ['sometimes', 'accepted'],
        ]);
        $actorId = $request->user()->id;
        $changed = $accounts->administer($actorId, function () use ($user, $data, $accounts): array {
            $target = User::query()->lockForUpdate()->findOrFail($user);
            if (($data['role'] ?? User::ROLE_ADMIN) !== User::ROLE_ADMIN || array_key_exists('is_active', $data) && ! $data['is_active']) {
                $accounts->requireAnotherAdministrator($target);
            }
            $target->forceFill(collect($data)->only(['role', 'is_active'])->all());
            if (isset($data['approve']) && $target->approved_at === null) {
                $target->approved_at = now();
            }
            $changed = array_keys($target->getDirty());
            if ($target->isDirty(['role', 'is_active'])) {
                $accounts->revokeSessions($target);
            } else {
                $target->save();
            }

            return $changed;
        });
        if ($changed !== []) {
            $accounts->audit('admin_updated_user', $actorId, $user, ['fields' => $changed]);
        }

        return response()->json(null, 204);
    }

    public function resetPassword(Request $request, int $user, AccountManager $accounts): JsonResponse
    {
        $password = Str::random(32);
        $actorId = $request->user()->id;
        abort_if($actorId === $user, 409, 'Modifiez votre mot de passe depuis Mon compte.');
        $accounts->administer($actorId, function () use ($user, $password, $accounts): void {
            $target = User::query()->lockForUpdate()->findOrFail($user);
            $accounts->requireAnotherAdministrator($target);
            $target->forceFill(['password' => $password, 'must_change_password' => true]);
            $accounts->revokeSessions($target);
        });
        $accounts->audit('admin_reset_password', $actorId, $user);

        return response()->json(['temporary_password' => $password]);
    }

    public function revoke(Request $request, int $user, AccountManager $accounts): JsonResponse
    {
        $actorId = $request->user()->id;
        $accounts->administer($actorId, fn () => $accounts->revokeSessions(User::query()->lockForUpdate()->findOrFail($user)));
        $accounts->audit('admin_revoked_sessions', $actorId, $user);

        return response()->json(null, 204);
    }

    public function destroy(Request $request, int $user, AccountManager $accounts): JsonResponse
    {
        $request->validate(['confirmed' => ['accepted']]);
        $actorId = $request->user()->id;
        $accounts->administer($actorId, function () use ($user, $accounts): void {
            $target = User::query()->lockForUpdate()->findOrFail($user);
            $accounts->requireAnotherAdministrator($target);
            abort_if(DB::table('import_jobs')->where('user_id', $user)->whereIn('status', ['pending', 'running'])->exists()
                || DB::table('external_fetch_jobs')->where('user_id', $user)
                    ->whereIn('status', ['pending', 'claimed', 'running'])->exists(),
                409, 'Ce compte possède encore des tâches en cours.');
            $accounts->revokeSessions($target);
            DB::table('account_settings')->where('inbound_user_id', $user)->update([
                'inbound_user_id' => User::query()->where('role', User::ROLE_ADMIN)->where('is_active', true)
                    ->whereNotNull('approved_at')->where('must_change_password', false)->whereKeyNot($user)->min('id'),
            ]);
            $target->delete();
        });
        $accounts->audit('admin_deleted_user', $actorId, $user);

        return response()->json(null, 204);
    }
}
