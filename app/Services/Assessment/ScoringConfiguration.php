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
            $row['anonymous'] = ! $self && ($row['anonymous'] ?? true);
            $row['anonymity_threshold'] = $row['anonymous']
                ? ($row['anonymity_threshold'] ?? CategoryPrivacy::DEFAULT_THRESHOLD) : null;

            return $row;
        }, $rows);
    }

    public static function snapshot(ScoringPolicy $policy): array
    {
        $data = Validator::make($policy->only('missing_policy', 'categories'), [
            'missing_policy' => ['required', 'in:strict,omit_optional'],
            'categories' => ['required', 'array', 'min:1', 'max:30'],
            'categories.*.reviewer_category_id' => ['required', 'integer', 'distinct', 'exists:reviewer_categories,id'],
            'categories.*.weight' => ['required', 'numeric', 'between:0,100'],
            'categories.*.minimum' => ['required', 'integer', 'between:1,1000'],
            'categories.*.anonymous' => ['sometimes', 'nullable', 'boolean'],
            'categories.*.anonymity_threshold' => ['sometimes', 'nullable', 'integer', 'between:2,1000'],
            'categories.*.instrument_version_id' => ['nullable', 'integer', 'exists:instrument_versions,id'],
        ])->validate();

        $categories = ReviewerCategory::whereKey(array_column($data['categories'], 'reviewer_category_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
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
            $threshold = $anonymous ? ($explicit ? ($item['anonymity_threshold'] ?? null) : CategoryPrivacy::DEFAULT_THRESHOLD) : null;
            if ($category->is_self && $explicit && (bool) $item['anonymous']) {
                throw ValidationException::withMessages(['categories' => 'Penilaian diri tidak dapat dijadikan anonim.']);
            }
            if ($anonymous && $threshold === null) {
                throw ValidationException::withMessages(['categories' => 'Isi ambang anonimitas minimal 2 untuk setiap kategori anonim.']);
            }
            if (! $explicit && ! $category->is_self && $item['minimum'] < CategoryPrivacy::DEFAULT_THRESHOLD) {
                throw ValidationException::withMessages(['categories' => 'Konfigurasi lama memerlukan minimal tiga penilai berbeda. Atur anonimitas dan ambang secara eksplisit untuk mengubahnya.']);
            }

            $total += $weight;
            $snapshot[(string) $category->id] = [
                'code' => $category->code,
                'name' => $category->name,
                'is_self' => $category->is_self,
                'weight' => $weight,
                'minimum' => $category->is_self ? 1 : (int) $item['minimum'],
            ];
            // Keep the exact old snapshot shape for equivalent legacy data.
            if ($explicit || ($category->is_self && $weight > 0)) {
                $snapshot[(string) $category->id]['anonymous'] = $anonymous;
                $snapshot[(string) $category->id]['anonymity_threshold'] = $threshold === null ? null : (int) $threshold;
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
