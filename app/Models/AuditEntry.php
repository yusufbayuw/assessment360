<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['context' => 'array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @param array<string, int|string|bool|null> $context */
    public static function record(string $event, Model $subject, ?User $actor = null, array $context = []): void
    {
        self::create([
            'event' => $event,
            'actor_id' => $actor?->getKey(),
            'subject_type' => class_basename($subject),
            'subject_id' => $subject->getKey(),
            'context' => $context ?: null,
        ]);
    }
}
