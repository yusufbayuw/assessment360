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
        static::saving(function (self $unit): void {
            $unit->validateHierarchy('parent_id');
            $unit->validateActiveReference('parent_id', self::class);
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
