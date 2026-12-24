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
            $table->string('result_validity', 32)->default('normal')->index();
            $table->foreignId('correction_requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('replacement_period_id')->nullable()->unique()->constrained('assessment_periods')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('assessment_periods')->where('result_validity', '!=', 'normal')->orWhereNotNull('replacement_period_id')->exists()
            || DB::table('audit_entries')->where('event', 'like', 'correction.%')->exists()) {
            throw new RuntimeException('Rollback akan menghilangkan pengendalian koreksi hasil. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->dropForeign(['replacement_period_id']);
            $table->dropUnique(['replacement_period_id']);
            $table->dropColumn('replacement_period_id');
            $table->dropConstrainedForeignId('correction_requested_by');
            $table->dropIndex(['result_validity']);
            $table->dropColumn('result_validity');
        });
    }
};
