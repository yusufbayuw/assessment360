<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->json('result_interpretation_policy')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('assessment_periods')->whereNotNull('result_interpretation_policy')->exists()) {
            throw new RuntimeException('Rollback menghapus kebijakan interpretasi hasil. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->dropColumn('result_interpretation_policy');
        });
    }
};
