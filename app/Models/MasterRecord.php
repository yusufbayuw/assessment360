<?php

namespace App\Models;

use App\Services\Assessment\MasterDataDeletion;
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
        static::deleting(fn (self $record) => app(MasterDataDeletion::class)->assertDeletable($record));
    }

    protected function validateActiveReference(string $field, string $model): void
    {
        if ($this->isDirty($field) && $this->getAttribute($field) !== null
            && ! $model::whereKey($this->getAttribute($field))->where('active', true)->exists()) {
            throw ValidationException::withMessages([$field => 'Referensi baru harus menggunakan master data aktif.']);
        }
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
