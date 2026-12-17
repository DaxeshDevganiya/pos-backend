<?php

namespace App\Models;

use App\Enums\AdminUserRole;
use Illuminate\Foundation\Auth\User as Authenticatable;

class AdminUser extends Authenticatable
{
    protected $table = 'admin_users';

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'last_login_at',
        'remember_token',
    ];

    protected $hidden = ['password', 'remember_token'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'role' => AdminUserRole::class,
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
