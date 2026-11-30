<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public $timestamps = false;

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role_id',
        'habilitado',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'habilitado' => 'boolean',
        ];
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function hasPermission(string $permission): bool
    {
        $role = $this->relationLoaded('role') ? $this->role : $this->role()->first();
        $roleName = strtoupper($role ? ($role->nom_rol ?? $role->role_name ?? '') : '');

        if ((int) $this->role_id === 1 || str_contains($roleName, 'ADMIN')) {
            return true;
        }

        $permisos = $role ? ($role->permisos ?? []) : [];
        if (!is_array($permisos)) {
            return false;
        }

        return in_array($permission, $permisos, true);
    }
}
