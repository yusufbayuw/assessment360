<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeResultFollowup extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['aggregate_result_id', 'recorded_by', 'reason'];

    protected function casts(): array
    {
        return ['reason' => 'encrypted'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \DomainException('Catatan penyelesaian administratif bersifat tetap.'));
        static::deleting(fn () => throw new \DomainException('Catatan penyelesaian administratif bersifat tetap.'));
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
