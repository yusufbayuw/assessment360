<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instrument_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('instrument_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('instrument_template_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('definition');
            $table->timestamp('frozen_at')->nullable();
            $table->char('checksum', 64)->nullable();
            $table->timestamps();
            $table->unique(['instrument_template_id', 'version'], 'template_version_unique');
        });

        Schema::create('scoring_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('missing_policy', 20)->default('strict');
            $table->json('categories');
            $table->timestamps();
        });

        Schema::create('assessment_periods', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('year');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 20)->default('draft');
            $table->json('scope_unit_ids');
            $table->json('scope_employee_ids');
            $table->foreignId('scoring_policy_id')->constrained()->restrictOnDelete();
            $table->json('frozen_scoring_policy')->nullable();
            $table->dateTime('publish_not_before')->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at']);
            $table->index(['status', 'ends_at']);
        });

        Schema::create('period_employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('organizational_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('position_id')->constrained()->restrictOnDelete();
            $table->json('identity_snapshot');
            $table->unique(['assessment_period_id', 'employee_id'], 'period_employee_unique');
            $table->index(['assessment_period_id', 'organizational_unit_id'], 'period_employee_unit');
        });

        Schema::create('period_instrument_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('position_id')->constrained()->restrictOnDelete();
            $table->foreignId('reviewer_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('instrument_version_id')->constrained()->restrictOnDelete();
            $table->unique(['assessment_period_id', 'position_id', 'reviewer_category_id'], 'period_position_category_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('period_instrument_rules');
        Schema::dropIfExists('period_employees');
        Schema::dropIfExists('assessment_periods');
        Schema::dropIfExists('scoring_policies');
        Schema::dropIfExists('instrument_versions');
        Schema::dropIfExists('instrument_templates');
    }
};
