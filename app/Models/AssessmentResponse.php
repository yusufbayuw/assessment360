<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Hidden(['answers'])]
class AssessmentResponse extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['assessment_period_id', 'period_employee_id', 'reviewer_category_id', 'instrument_version_id', 'answers'];

    protected function casts(): array
    {
        return ['answers' => 'encrypted:array'];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new \DomainException('Jawaban terkirim bersifat tetap.');
        });
        static::deleting(function (): never {
            throw new \DomainException('Jawaban terkirim bersifat tetap.');
        });
    }
}
