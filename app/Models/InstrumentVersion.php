<?php

namespace App\Models;

use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\PayloadChecksum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InstrumentVersion extends Model
{
    protected $fillable = ['instrument_template_id', 'version', 'definition'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'builder_modes' => 'array', 'frozen_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $version): void {
            if ($version->getOriginal('frozen_at') !== null && $version->isDirty()) {
                throw new \DomainException('Versi instrumen telah dibekukan.');
            }

            if ($version->isDirty('definition')) {
                InstrumentDefinition::validate($version->definition ?? []);
            }
        });
        static::deleting(function (): never {
            throw new \DomainException('Versi instrumen tidak dapat dihapus.');
        });
    }

    public function instrumentTemplate(): BelongsTo
    {
        return $this->belongsTo(InstrumentTemplate::class);
    }

    public function builderDraft(): HasOne
    {
        return $this->hasOne(InstrumentBuilderDraft::class);
    }

    public function freeze(): void
    {
        if ($this->frozen_at !== null) {
            return;
        }

        $this->forceFill([
            'frozen_at' => now(),
            'checksum' => PayloadChecksum::of($this->definition),
        ])->save();
    }
}
