<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class AccountManager
{
    public function bootstrap(string $username, string $password): User
    {
        return DB::transaction(function () use ($username, $password): User {
            $settings = DB::table('account_settings')->lockForUpdate()->find(1);
            abort_if($settings->initialized_at !== null, 409, 'Le premier administrateur existe déjà.');
            $admin = new User(compact('username', 'password'));
            $admin->forceFill(['role' => User::ROLE_ADMIN, 'approved_at' => now()])->save();

            foreach (['data_collections', 'monitoring_rules', 'import_jobs', 'collection_coverages', 'source_sync_states', 'external_fetch_jobs'] as $table) {
                DB::table($table)->whereNull('user_id')->update(['user_id' => $admin->id]);
            }

            DB::table('user_observations')->insertUsing(
                ['user_id', 'observation_id'],
                DB::table('observations')->selectRaw('? AS user_id, id', [$admin->id])
                    ->whereNotExists(fn ($query) => $query->from('collection_observations')
                        ->whereColumn('observation_id', 'observations.id'))
                    ->whereNotExists(fn ($query) => $query->from('monitoring_rule_observations')
                        ->whereColumn('observation_id', 'observations.id')),
            );

            DB::table('account_settings')->where('id', 1)->update([
                'initialized_at' => now(),
                'inbound_user_id' => $admin->id,
            ]);

            return $admin;
        });
    }

    /**
     * Serialise account administration so concurrent changes cannot remove the
     * last usable administrator or use a role that was just withdrawn.
     */
    public function administer(int $actorId, callable $operation): mixed
    {
        return DB::transaction(function () use ($actorId, $operation) {
            DB::table('account_settings')->lockForUpdate()->find(1);
            $actor = User::query()->lockForUpdate()->find($actorId);
            abort_unless($actor?->canSignIn() && $actor->isAdministrator() && ! $actor->must_change_password, 403);

            return $operation();
        }, 3);
    }

    public function requireAnotherAdministrator(User $user): void
    {
        if ($user->isAdministrator() && $user->canSignIn() && ! $user->must_change_password) {
            abort_unless(User::query()->where('role', User::ROLE_ADMIN)->where('is_active', true)
                ->whereNotNull('approved_at')->where('must_change_password', false)
                ->whereKeyNot($user->id)->exists(), 409, 'Le dernier administrateur actif doit rester en mesure de se connecter.');
        }
    }

    public function revokeSessions(User $user, ?string $preserveSession = null): void
    {
        $user->forceFill([
            'session_version' => $user->session_version + 1,
            'remember_token' => Str::random(60),
        ])->save();

        DB::table('sessions')->where('user_id', $user->id)
            ->when($preserveSession !== null, fn ($query) => $query->where('id', '!=', $preserveSession))
            ->delete();
    }

    public function audit(string $event, ?int $actorId, ?int $targetId = null, array $details = []): void
    {
        Log::notice('accounts.'.$event, ['actor_id' => $actorId, 'target_id' => $targetId] + $details);
    }
}
