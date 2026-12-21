<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable
{
    public const ROLE_USER = 'user';

    public const ROLE_ADMIN = 'admin';

    protected $fillable = ['username', 'password'];

    protected $hidden = ['password', 'remember_token', 'session_version'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'approved_at' => 'immutable_datetime',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'session_version' => 'integer',
        ];
    }

    public function canSignIn(): bool
    {
        return $this->is_active && $this->approved_at !== null;
    }

    public function isAdministrator(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function profile(): array
    {
        return $this->only(['id', 'username', 'role', 'must_change_password', 'map_background']);
    }
}
