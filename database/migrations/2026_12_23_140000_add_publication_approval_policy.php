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
            $table->string('publication_policy')->default('maker_checker');
            $table->foreignId('processed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('approval_submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('approval_return_reason', 500)->nullable();
        });
        DB::table('assessment_periods')->update(['publication_policy' => 'direct']);
    }

    public function down(): void
    {
        if (DB::table('assessment_periods')->where('publication_policy', '!=', 'direct')->orWhereNotNull('processed_by')->orWhereNotNull('approval_return_reason')->exists()) {
            throw new RuntimeException('Rollback menghapus kebijakan dan riwayat persetujuan. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('processed_by');
            $table->dropConstrainedForeignId('approval_submitted_by');
            $table->dropColumn(['publication_policy', 'processed_at', 'approval_return_reason']);
        });
    }
};
