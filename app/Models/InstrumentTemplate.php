<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstrumentTemplate extends Model
{
    protected $fillable = ['code', 'name', 'description'];

    public function versions(): HasMany
    {
        return $this->hasMany(InstrumentVersion::class);
    }
}
