<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_settings', function (Blueprint $table): void {
            $table->json('retention_review_policy')->nullable();
        });
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->timestamp('retention_hold_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('application_settings')->whereNotNull('retention_review_policy')->exists()
            || DB::table('assessment_periods')->whereNotNull('retention_hold_at')->exists()
            || DB::table('audit_entries')->where('event', 'like', 'retention.%')->exists()) {
            throw new RuntimeException('Rollback akan menghilangkan kebijakan retensi. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::table('assessment_periods', fn (Blueprint $table) => $table->dropColumn('retention_hold_at'));
        Schema::table('application_settings', fn (Blueprint $table) => $table->dropColumn('retention_review_policy'));
    }
};
