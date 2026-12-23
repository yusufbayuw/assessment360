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
            $table->json('employee_portal_policy')->nullable();
        });
        Schema::create('employee_portal_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained()->restrictOnDelete();
            $table->string('password');
            $table->boolean('active')->default(true);
            $table->boolean('must_change_password')->default(true);
            $table->unsignedInteger('credential_version')->default(1);
            $table->timestamps();
        });
        Schema::create('employee_result_acknowledgements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aggregate_result_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamp('confirmed_at');
            $table->text('response')->nullable();
            $table->boolean('clarification_requested')->default(false);
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('resolution')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('employee_result_acknowledgements')->exists() || DB::table('employee_portal_accounts')->exists()
            || DB::table('assessment_periods')->whereNotNull('employee_portal_policy')->exists()) {
            throw new RuntimeException('Rollback menghapus data portal pegawai. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::dropIfExists('employee_result_acknowledgements');
        Schema::dropIfExists('employee_portal_accounts');
        Schema::table('assessment_periods', fn (Blueprint $table) => $table->dropColumn('employee_portal_policy'));
    }
};
