<?php

namespace App\Models;

use App\Enums\RecipientType;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['recipient_name'])]
class ReviewerRecipient extends Model
{
    public $timestamps = false;

    protected $fillable = ['assessment_period_id', 'type', 'employee_id', 'recipient_name'];

    protected function casts(): array
    {
        return ['type' => RecipientType::class, 'recipient_name' => 'encrypted'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function displayName(): string
    {
        return match ($this->type) {
            RecipientType::Internal => $this->employee->full_name,
            RecipientType::NamedExternal => $this->recipient_name,
            RecipientType::UnidentifiedExternal => 'Penilai Eksternal',
        };
    }
}
