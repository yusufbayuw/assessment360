<?php

namespace App\Models;

use App\Enums\AdminRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;

#[Fillable(['name', 'email', 'password', 'role', 'active', 'custom_admin_role_id', 'scope_unit_id', 'scope_include_subunits'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => AdminRole::class,
            'active' => 'boolean',
            'scope_include_subunits' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->role === AdminRole::SuperAdministrator || ($user->exists && $user->getOriginal('role') === AdminRole::SuperAdministrator)) {
                if ($user->custom_admin_role_id !== null || $user->scope_unit_id !== null || $user->role !== AdminRole::SuperAdministrator) {
                    throw ValidationException::withMessages(['role' => 'Administrator Sistem tidak dapat diganti atau dibatasi cakupannya.']);
                }
            } elseif ($user->custom_admin_role_id !== null) {
                if ($user->isDirty('custom_admin_role_id') && ! CustomAdminRole::whereKey($user->custom_admin_role_id)->where('active', true)->exists()) {
                    throw ValidationException::withMessages(['custom_admin_role_id' => 'Pilih peran khusus yang aktif.']);
                }
                $user->role = AdminRole::Monitor;
            }
            if ($user->scope_unit_id === null) {
                $user->scope_include_subunits = false;
            }
        });
    }

    public function customAdminRole(): BelongsTo
    {
        return $this->belongsTo(CustomAdminRole::class);
    }

    public function scopeUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'scope_unit_id');
    }

    public function roleLabel(): string
    {
        return $this->custom_admin_role_id !== null ? ($this->customAdminRole ? $this->customAdminRole->name.($this->customAdminRole->active ? '' : ' (nonaktif)') : 'Peran tidak tersedia') : ($this->role?->label() ?? 'Tanpa peran');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->active && ($this->custom_admin_role_id !== null
            ? $this->customAdminRole()->where('active', true)->exists()
            : $this->role instanceof AdminRole);
    }

    public function hasPermission(string $permission): bool
    {
        if (! $this->active || ($this->scope_unit_id !== null && ! in_array($permission, AdminRole::UNIT_PERMISSIONS, true))) {
            return false;
        }
        if ($this->custom_admin_role_id === null) {
            return $this->role?->allows($permission) ?? false;
        }
        $role = $this->customAdminRole()->first();

        return $role?->active && array_key_exists($permission, AdminRole::delegablePermissions())
            && in_array($permission, $role->permissions, true);
    }

    private ?array $frozenExportScope = null;

    public function freezeExportScope(): void
    {
        $this->frozenExportScope = $this->unitScopeIds();
    }

    /** Null means all organizational units; an empty array means no units. */
    public function unitScopeIds(): ?array
    {
        if ($this->scope_unit_id === null) {
            return null;
        }
        if ($this->frozenExportScope !== null) {
            return $this->frozenExportScope;
        }
        $ids = [(int) $this->scope_unit_id];
        if ($this->scope_include_subunits) {
            $children = OrganizationalUnit::get(['id', 'parent_id'])->groupBy('parent_id');
            $seen = array_fill_keys($ids, true);
            for ($index = 0; $index < count($ids); $index++) {
                foreach ($children->get($ids[$index], collect()) as $child) {
                    if (! isset($seen[$child->id])) {
                        $seen[$child->id] = true;
                        $ids[] = (int) $child->id;
                    }
                }
            }
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    public function limitParticipantUnits(Builder $query): Builder
    {
        $ids = $this->unitScopeIds();

        return $ids === null ? $query : $query->whereIn('period_employees.organizational_unit_id', $ids);
    }
}
