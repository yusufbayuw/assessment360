<?php

namespace App\Services\Assessment;

use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ScoringConfiguration
{
    /** Populate explicit fields for editing old drafts without inheriting changed defaults. */
    public static function formRows(array $rows): array
    {
        $categories = ReviewerCategory::whereKey(array_column($rows, 'reviewer_category_id'))->get()->keyBy('id');

        return array_map(function (array $row) use ($categories): array {
            $category = $categories->get($row['reviewer_category_id'] ?? null);
            $self = $category?->is_self ?? false;
            $row['minimum'] = $self ? 1 : ($row['minimum'] ?? CategoryPrivacy::DEFAULT_THRESHOLD);
            $explicit = isset($row['anonymous']);
            $row['anonymous'] = ! $self && ($row['anonymous'] ?? true);
            // When editing a legacy policy, never lower the old effective minimum.
            if ($row['anonymous']) {
                $oldThreshold = $row['anonymity_threshold'] ?? ($explicit ? $row['minimum'] : CategoryPrivacy::DEFAULT_THRESHOLD);
                $row['minimum'] = max((int) $row['minimum'], (int) $oldThreshold);
            }
            unset($row['anonymity_threshold']);
            // A copied legacy row must explicitly hydrate the native select.
            // Never inherit a newer master relationship when editing old data.
            $row['relationship_policy'] ??= ['type' => 'manual'];

            return $row;
        }, $rows);
    }

    public static function normalizeRows(array $rows, array $snapshot): array
    {
        return array_map(function (array $row) use ($snapshot): array {
            $category = $snapshot['categories'][$row['reviewer_category_id']];
            if (array_key_exists('anonymous', $category)) {
                $row['minimum'] = $category['minimum'];
                $row['anonymous'] = $category['anonymous'];
                unset($row['anonymity_threshold']);
            }

            unset($row['relationship_policy']);
            if (isset($category['relationship_policy'])) {
                $row['relationship_policy'] = $category['relationship_policy'];
            }

            return $row;
        }, $rows);
    }

    public static function snapshot(ScoringPolicy $policy, bool $lock = true): array
    {
        $data = Validator::make($policy->only('missing_policy', 'categories'), [
            'missing_policy' => ['required', 'in:strict,omit_optional'],
            'categories' => ['required', 'array', 'min:1', 'max:30'],
            'categories.*.reviewer_category_id' => ['required', 'integer', 'distinct', 'exists:reviewer_categories,id'],
            'categories.*.weight' => ['required', 'numeric', 'between:0,100'],
            'categories.*.minimum' => ['required', 'integer', 'between:1,1000'],
            'categories.*.anonymous' => ['sometimes', 'nullable', 'boolean'],
            'categories.*.anonymity_threshold' => ['sometimes', 'nullable', 'integer', 'between:1,1000'],
            'categories.*.relationship_policy' => ['sometimes', 'nullable', 'array'],
            'categories.*.instrument_version_id' => ['nullable', 'integer', 'exists:instrument_versions,id'],
        ])->validate();

        $categories = ReviewerCategory::whereKey(array_column($data['categories'], 'reviewer_category_id'))->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $snapshot = [];
        $total = 0;
        $selfCount = 0;
        foreach ($data['categories'] as $item) {
            $category = $categories->get($item['reviewer_category_id']);
            $weight = (float) $item['weight'];
            if ($category === null || ! $category->active) {
                throw ValidationException::withMessages(['categories' => 'Kategori penilai harus aktif.']);
            }
            if ($category->is_self && ++$selfCount > 1) {
                throw ValidationException::withMessages(['categories' => 'Hanya satu kategori penilaian diri yang diperbolehkan.']);
            }

            // Explicit privacy policy is copied into the snapshot. Missing fields are
            // legacy data, not a request to inherit today's mutable category defaults.
            $explicit = isset($item['anonymous']);
            $anonymous = ! $category->is_self && ($explicit ? (bool) $item['anonymous'] : true);
            $minimum = (int) $item['minimum'];
            if ($anonymous) {
                $minimum = max($minimum, (int) ($item['anonymity_threshold'] ?? ($explicit ? $minimum : CategoryPrivacy::DEFAULT_THRESHOLD)));
            }
            if ($category->is_self && $explicit && (bool) $item['anonymous']) {
                throw ValidationException::withMessages(['categories' => 'Penilaian diri tidak dapat dijadikan anonim.']);
            }
            if (! $explicit && ! $category->is_self && $item['minimum'] < CategoryPrivacy::DEFAULT_THRESHOLD) {
                throw ValidationException::withMessages(['categories' => 'Konfigurasi lama memerlukan minimal tiga penilai berbeda. Atur anonimitas secara eksplisit untuk mengubahnya.']);
            }

            $total += $weight;
            $snapshot[(string) $category->id] = [
                'code' => $category->code,
                'name' => $category->name,
                'is_self' => $category->is_self,
                'weight' => $weight,
                'minimum' => $category->is_self ? 1 : $minimum,
            ];
            $relationship = ReviewerRelationshipPolicy::normalize($item['relationship_policy'] ?? null, $snapshot[(string) $category->id]['minimum'], $category->is_self);
            if ($relationship !== null) {
                $snapshot[(string) $category->id]['relationship_policy'] = $relationship;
            }
            // Keep the exact old snapshot shape for equivalent legacy data.
            if ($explicit || ($category->is_self && $weight > 0)) {
                $snapshot[(string) $category->id]['anonymous'] = $anonymous;
            }
            if (isset($item['instrument_version_id'])) {
                $snapshot[(string) $category->id]['instrument_version_id'] = (int) $item['instrument_version_id'];
            }
        }
        if (abs($total - 100) >= 0.00001) {
            throw ValidationException::withMessages(['categories' => 'Total bobot kategori harus 100.']);
        }

        return ['engine' => 1, 'missing_policy' => $data['missing_policy'], 'categories' => $snapshot];
    }
}
