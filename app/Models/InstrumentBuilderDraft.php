<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstrumentBuilderDraft extends Model
{
    protected $attributes = ['revision' => 0];

    protected $fillable = ['user_id', 'instrument_template_id', 'instrument_version_id', 'base_checksum', 'state', 'revision'];

    protected function casts(): array
    {
        return ['state' => 'array', 'revision' => 'integer'];
    }

    public function instrumentTemplate(): BelongsTo
    {
        return $this->belongsTo(InstrumentTemplate::class);
    }

    public function instrumentVersion(): BelongsTo
    {
        return $this->belongsTo(InstrumentVersion::class);
    }
}
