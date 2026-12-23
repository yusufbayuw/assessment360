<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviewer_categories', fn (Blueprint $table) => $table->json('relationship_policy')->nullable());
    }

    public function down(): void
    {
        if (DB::table('reviewer_categories')->whereNotNull('relationship_policy')->exists()) {
            throw new RuntimeException('Kebijakan hubungan telah digunakan. Pulihkan cadangan sebelum upgrade.');
        }
        foreach (['scoring_policies' => 'categories', 'participant_plans' => 'configuration', 'period_employees' => 'frozen_configuration', 'assessment_periods' => 'frozen_scoring_policy'] as $table => $column) {
            if (DB::table($table)->where($column, 'like', '%"relationship_policy"%')->exists()) {
                throw new RuntimeException('Kebijakan hubungan telah disimpan. Pulihkan cadangan sebelum upgrade.');
            }
        }
        Schema::table('reviewer_categories', fn (Blueprint $table) => $table->dropColumn('relationship_policy'));
    }
};
