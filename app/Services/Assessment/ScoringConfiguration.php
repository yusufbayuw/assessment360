<?php

namespace App\Services\Assessment;

use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ScoringConfiguration
{
    public static function snapshot(ScoringPolicy $policy): array
    {
        $data = Validator::make($policy->only('missing_policy', 'categories'), [
            'missing_policy' => ['required', 'in:strict,omit_optional'],
            'categories' => ['required', 'array', 'min:1', 'max:30'],
            'categories.*.reviewer_category_id' => ['required', 'integer', 'distinct', 'exists:reviewer_categories,id'],
            'categories.*.weight' => ['required', 'numeric', 'between:0,100'],
            'categories.*.minimum' => ['required', 'integer', 'between:1,1000'],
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
            if ($category->is_self && $weight !== 0.0) {
                throw ValidationException::withMessages(['categories' => 'Bobot penilaian diri harus 0% karena tidak termasuk skor agregat.']);
            }
            if ($category->is_self && ++$selfCount > 1) {
                throw ValidationException::withMessages(['categories' => 'Hanya satu kategori penilaian diri yang diperbolehkan.']);
            }
            if (! $category->is_self && $item['minimum'] < 3) {
                throw ValidationException::withMessages(['categories' => 'Hasil kategori penilai membutuhkan minimal tiga penilai berbeda.']);
            }

            $total += $weight;
            $snapshot[(string) $category->id] = [
                'code' => $category->code,
                'name' => $category->name,
                'is_self' => $category->is_self,
                'weight' => $weight,
                'minimum' => $category->is_self ? 1 : (int) $item['minimum'],
            ];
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
