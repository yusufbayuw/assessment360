<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve the effective policy for every existing master category.
        // Frozen periods and published reports are intentionally not touched.
        DB::table('reviewer_categories')
            ->where('is_self', false)->where('anonymous', true)
            ->whereColumn('default_minimum', '<', 'anonymity_threshold')
            ->update(['default_minimum' => DB::raw('anonymity_threshold')]);
        DB::table('reviewer_categories')->where('is_self', false)->where('anonymous', true)
            ->update(['anonymity_threshold' => DB::raw('default_minimum')]);
        DB::table('reviewer_categories')->where('is_self', true)
            ->update(['default_minimum' => 1, 'anonymous' => false, 'anonymity_threshold' => null]);
        DB::table('reviewer_categories')->where('anonymous', false)
            ->update(['anonymity_threshold' => null]);
    }

    public function down(): void
    {
        // Older binaries cannot interpret a newly frozen one-minimum policy.
        // The previous independent values cannot be reconstructed.
        if (DB::table('reviewer_categories')->exists()
            || DB::table('scoring_policies')->exists()
            || DB::table('participant_plans')->exists()
            || DB::table('period_employees')->exists()) {
            throw new RuntimeException('Rollback dapat mengubah batas penilaian. Gunakan versi kompatibel atau pulihkan cadangan sebelum upgrade.');
        }
    }
};
