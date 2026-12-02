<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class ReviewerCategory extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_self', 'active'];

    protected function casts(): array
    {
        return [...parent::casts(), 'is_self' => 'boolean'];
    }
}
