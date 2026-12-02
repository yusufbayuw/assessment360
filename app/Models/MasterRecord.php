<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

abstract class MasterRecord extends Model
{
    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::created(fn (self $record) => AuditEntry::record('master.created', $record, Auth::guard('web')->user()));
        static::updated(fn (self $record) => AuditEntry::record('master.updated', $record, Auth::guard('web')->user()));
    }

    protected function validateHierarchy(string $field): void
    {
        $ancestorId = $this->getAttribute($field);
        $visited = [$this->getKey() => true];

        while ($ancestorId !== null) {
            if (isset($visited[$ancestorId])) {
                throw ValidationException::withMessages([$field => 'Hierarki tidak boleh membentuk siklus.']);
            }

            $visited[$ancestorId] = true;
            $ancestorId = static::whereKey($ancestorId)->value($field);
        }
    }
}
