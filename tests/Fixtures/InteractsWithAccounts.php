<?php

namespace Tests\Fixtures;

use App\Http\Middleware\AccountSession;
use App\Models\User;

trait InteractsWithAccounts
{
    private function account(string $username = 'observateur', string $role = User::ROLE_USER): User
    {
        return tap(new User(['username' => $username, 'password' => 'Un mot de passe de test unique.']), function (User $user) use ($role): void {
            $user->forceFill(['role' => $role, 'approved_at' => now()])->save();
            $user->refresh();
        });
    }

    private function signInAs(User $user): void
    {
        $this->actingAs($user, 'web')->withSession([AccountSession::VERSION => $user->session_version]);
    }
}
