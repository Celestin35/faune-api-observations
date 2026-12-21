<?php

namespace App\Services\Accounts;

use Illuminate\Http\Request;

final class AccountRules
{
    public static function normalizeUsername(Request $request): void
    {
        $username = $request->input('username');
        if (is_string($username)) {
            $request->merge(['username' => strtolower(trim($username))]);
        }
    }

    public static function username(): array
    {
        return ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_.-]{2,39}\z/D'];
    }

    public static function password(): array
    {
        return ['required', 'string', 'min:15', 'max:128'];
    }
}
