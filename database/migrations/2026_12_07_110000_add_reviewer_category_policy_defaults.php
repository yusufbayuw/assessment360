<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviewer_categories', function (Blueprint $table): void {
            $table->decimal('default_weight', 8, 5)->default(0);
            $table->unsignedSmallInteger('default_minimum')->default(3);
            $table->boolean('anonymous')->default(true);
            $table->unsignedSmallInteger('anonymity_threshold')->nullable()->default(3);
        });
        DB::table('reviewer_categories')->where('is_self', true)->update([
            'default_minimum' => 1, 'anonymous' => false, 'anonymity_threshold' => null,
        ]);
    }

    public function down(): void
    {
        // Older binaries do not understand configurable disclosure or weighted self-assessment.
        // Never discard stored policies or defaults during a data-bearing rollback.
        if (DB::table('reviewer_categories')->exists()
            || DB::table('scoring_policies')->exists()
            || DB::table('participant_plans')->exists()
            || DB::table('period_employees')->exists()) {
            throw new RuntimeException('Rollback dapat menghilangkan konfigurasi penilaian. Gunakan versi aplikasi yang kompatibel atau pulihkan cadangan sebelum upgrade.');
        }

        Schema::table('reviewer_categories', function (Blueprint $table): void {
            $table->dropColumn(['default_weight', 'default_minimum', 'anonymous', 'anonymity_threshold']);
        });
    }
};
