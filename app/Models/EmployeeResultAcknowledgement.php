<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeResultAcknowledgement extends Model
{
    protected $fillable = ['aggregate_result_id', 'confirmed_at', 'response', 'clarification_requested', 'resolved_at', 'resolved_by', 'resolution'];

    protected function casts(): array
    {
        return [
            'confirmed_at' => 'immutable_datetime', 'response' => 'encrypted',
            'clarification_requested' => 'boolean', 'resolved_at' => 'immutable_datetime', 'resolution' => 'encrypted',
        ];
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(AggregateResult::class, 'aggregate_result_id');
    }

    public function statusLabel(): string
    {
        return $this->resolved_at ? 'Klarifikasi selesai' : ($this->clarification_requested ? 'Menunggu klarifikasi' : 'Dikonfirmasi');
    }
}
