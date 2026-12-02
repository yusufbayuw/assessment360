<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationalUnit extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'parent_id', 'type', 'active'];

    protected static function booted(): void
    {
        parent::booted();
        static::saving(fn (self $unit) => $unit->validateHierarchy('parent_id'));
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
