<?php

namespace App\Models;

use App\Enums\AdminRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CustomAdminRole extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'permissions', 'active'];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $role): void {
            $permissions = $role->permissions;
            if (! is_array($permissions) || $permissions === [] || collect($permissions)->contains(fn ($permission): bool => ! is_string($permission) || ! array_key_exists($permission, AdminRole::delegablePermissions()))) {
                throw ValidationException::withMessages(['permissions' => 'Pilih hanya izin yang dapat didelegasikan.']);
            }
            if (in_array('results.export', $permissions, true) && ! in_array('results', $permissions, true)) {
                throw ValidationException::withMessages(['permissions' => 'Ekspor hasil memerlukan izin melihat hasil.']);
            }
            $role->permissions = array_values(array_unique($permissions));
        });
        static::created(fn (self $role) => AuditEntry::record('admin_role.created', $role, Auth::guard('web')->user(), ['permissions' => implode(', ', $role->permissions), 'active' => $role->active]));
        static::updated(fn (self $role) => AuditEntry::record('admin_role.updated', $role, Auth::guard('web')->user(), ['permissions' => implode(', ', $role->permissions), 'active' => $role->active]));
    }
}
