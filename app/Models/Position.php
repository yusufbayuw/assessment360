<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class Position extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'category', 'level', 'active'];
}
