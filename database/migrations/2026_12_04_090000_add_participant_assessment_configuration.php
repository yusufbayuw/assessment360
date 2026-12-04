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
            $table->unsignedBigInteger('scoring_policy_id')->nullable()->change();
            $table->boolean('include_subunits')->default(false);
        });
        Schema::table('period_employees', function (Blueprint $table): void {
            $table->json('frozen_configuration')->nullable();
        });
        Schema::create('participant_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_policy_id')->nullable()->constrained('scoring_policies')->restrictOnDelete();
            $table->json('configuration');
            $table->timestamps();
            $table->unique(['assessment_period_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('participant_plans')->exists() || DB::table('period_employees')->whereNotNull('frozen_configuration')->exists()
            || DB::table('assessment_periods')->whereNull('scoring_policy_id')->exists() || DB::table('assessment_periods')->where('include_subunits', true)->exists()) {
            throw new RuntimeException('Rollback would discard participant assessment configuration. Restore a verified pre-upgrade backup instead.');
        }

        Schema::dropIfExists('participant_plans');
        Schema::table('period_employees', function (Blueprint $table): void {
            $table->dropColumn('frozen_configuration');
        });
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->dropColumn('include_subunits');
            $table->unsignedBigInteger('scoring_policy_id')->nullable(false)->change();
        });
    }
};
