<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Hidden(['password', 'credential_version'])]
class EmployeePortalAccount extends Authenticatable
{
    protected $fillable = ['employee_id', 'password', 'active', 'must_change_password', 'credential_version'];

    protected $attributes = ['active' => true, 'must_change_password' => true, 'credential_version' => 1];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'must_change_password' => 'boolean', 'credential_version' => 'integer'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
