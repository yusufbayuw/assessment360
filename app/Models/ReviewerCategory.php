<?php

namespace App\Models;

use App\Services\Assessment\CategoryPrivacy;
use App\Services\Assessment\ReviewerRelationshipPolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ReviewerCategory extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_self', 'active', 'default_weight', 'default_minimum', 'anonymous', 'relationship_policy'];

    protected $attributes = [
        'active' => true, 'is_self' => false,
        'default_weight' => 0, 'default_minimum' => CategoryPrivacy::DEFAULT_THRESHOLD,
        'anonymous' => true, 'anonymity_threshold' => CategoryPrivacy::DEFAULT_THRESHOLD,
    ];

    protected function casts(): array
    {
        return [...parent::casts(), 'is_self' => 'boolean', 'anonymous' => 'boolean',
            'default_weight' => 'decimal:5', 'default_minimum' => 'integer', 'anonymity_threshold' => 'integer', 'relationship_policy' => 'array'];
    }

    protected static function booted(): void
    {
        parent::booted();
        static::saving(fn (self $category) => $category->validatePolicyDefaults());
        static::created(fn (self $category) => $category->auditPolicyDefaults(true));
        static::updated(fn (self $category) => $category->auditPolicyDefaults(false));
    }

    private function auditPolicyDefaults(bool $created): void
    {
        $fields = ['is_self', 'default_weight', 'default_minimum', 'anonymous', 'anonymity_threshold', 'relationship_policy'];
        if ($created || $this->wasChanged($fields)) {
            AuditEntry::record('category.policy_defaults_saved', $this, Auth::guard('web')->user(), [
                'before' => $created ? null : json_encode(array_intersect_key($this->getOriginal(), array_flip($fields)), JSON_THROW_ON_ERROR),
                'after' => json_encode($this->only($fields), JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function validatePolicyDefaults(): void
    {
        if ($this->is_self) {
            $this->default_minimum = 1;
            $this->anonymous = false;
        }
        if (! $this->anonymous) {
            $this->anonymity_threshold = null;
        }
        // Validate raw attributes before Eloquent integer casts can silently truncate input.
        $data = $this->getAttributes();
        $validator = Validator::make($data, [
            'default_weight' => ['required', 'numeric', 'between:0,100'],
            'default_minimum' => ['required', 'integer', 'between:1,1000'],
            'anonymous' => ['required', 'boolean'],
        ]);
        $validator->validate();
        $this->relationship_policy = ReviewerRelationshipPolicy::normalize($this->relationship_policy, $this->default_minimum, $this->is_self);
        // Retain the legacy database column as a compatibility mirror only.
        // The single minimum is authoritative, including a value of one.
        $this->anonymity_threshold = $this->anonymous ? $this->default_minimum : null;
    }

    public function policyDefaults(): array
    {
        return [
            'weight' => (float) $this->default_weight,
            'minimum' => $this->is_self ? 1 : $this->default_minimum,
            'anonymous' => ! $this->is_self && $this->anonymous,
            ...($this->relationship_policy === null ? [] : ['relationship_policy' => $this->relationship_policy]),
        ];
    }
}
