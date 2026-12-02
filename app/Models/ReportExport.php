<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportExport extends Model
{
    use HasUuids;

    protected $fillable = ['requested_by', 'type', 'format', 'parameters', 'expires_at'];

    protected $attributes = ['status' => 'queued'];

    protected function casts(): array
    {
        return ['parameters' => 'array', 'expires_at' => 'immutable_datetime'];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function path(): string
    {
        return 'reports/'.$this->id.'/report.'.$this->format;
    }

    public function ready(): bool
    {
        return $this->status === 'ready' && $this->expires_at > now();
    }
}
