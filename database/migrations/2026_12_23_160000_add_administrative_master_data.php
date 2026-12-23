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
            $table->json('administrative_master_data')->nullable();
        });
        Schema::table('development_plans', function (Blueprint $table): void {
            $table->foreignId('responsible_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('responsible_name')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('application_settings')->whereNotNull('administrative_master_data')->exists()
            || DB::table('development_plans')->whereNotNull('responsible_employee_id')->exists()) {
            throw new RuntimeException('Rollback menghapus master data atau penanggung jawab. Pulihkan cadangan sebelum peningkatan.');
        }
        $legacyLabels = ['training' => 'Rekomendasi Pelatihan', 'follow_up' => 'Aktivitas Tindak Lanjut', 'coaching' => 'Pendampingan'];
        foreach (DB::table('development_plans')->select(['id', 'activities'])->lazyById(500) as $plan) {
            foreach (json_decode($plan->activities, true, flags: JSON_THROW_ON_ERROR) as $activity) {
                if (! isset($legacyLabels[$activity['type']]) || (isset($activity['type_label']) && $activity['type_label'] !== $legacyLabels[$activity['type']])) {
                    throw new RuntimeException('Rollback tidak mendukung jenis aktivitas khusus. Pulihkan cadangan sebelum peningkatan.');
                }
            }
        }
        Schema::table('development_plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('responsible_employee_id');
            $table->dropColumn('responsible_name');
        });
        Schema::table('application_settings', function (Blueprint $table): void {
            $table->dropColumn('administrative_master_data');
        });
    }
};
