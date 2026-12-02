<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviewer_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->string('username', 16)->unique();
            $table->string('password');
            $table->unsignedInteger('credential_version')->default(1);
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['id', 'assessment_period_id'], 'reviewer_id_period_unique');
        });

        Schema::create('reviewer_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('reviewer_account_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 24);
            $table->text('recipient_name')->nullable();
            $table->unique(['assessment_period_id', 'employee_id'], 'period_internal_reviewer_unique');
        });

        Schema::create('reviewer_issuances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::table('period_employees', function (Blueprint $table): void {
            $table->unique(['id', 'assessment_period_id'], 'participant_id_period_unique');
        });

        Schema::create('assessment_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('reviewer_account_id');
            $table->unsignedBigInteger('period_employee_id');
            $table->foreignId('reviewer_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('instrument_version_id')->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->foreign(['reviewer_account_id', 'assessment_period_id'], 'assignment_reviewer_period_fk')
                ->references(['id', 'assessment_period_id'])->on('reviewer_accounts')->restrictOnDelete();
            $table->foreign(['period_employee_id', 'assessment_period_id'], 'assignment_participant_period_fk')
                ->references(['id', 'assessment_period_id'])->on('period_employees')->restrictOnDelete();
            $table->unique(['assessment_period_id', 'reviewer_account_id', 'period_employee_id'], 'reviewer_participant_unique');
            $table->index(['assessment_period_id', 'status', 'reviewer_category_id'], 'assignment_progress_idx');
            $table->index(['assessment_period_id', 'period_employee_id', 'reviewer_category_id'], 'assignment_cohort_idx');
        });

        Schema::create('assessment_drafts', function (Blueprint $table): void {
            $table->foreignId('assessment_assignment_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('answers');
            $table->timestamps();
        });

        Schema::create('assessment_responses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('period_employee_id');
            $table->foreignId('reviewer_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('instrument_version_id')->constrained()->restrictOnDelete();
            $table->longText('answers');
            $table->foreign(['period_employee_id', 'assessment_period_id'], 'response_participant_period_fk')
                ->references(['id', 'assessment_period_id'])->on('period_employees')->restrictOnDelete();
            $table->index(['assessment_period_id', 'period_employee_id', 'reviewer_category_id'], 'response_cohort_idx');
        });

        Schema::create('document_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_templates');
        Schema::dropIfExists('assessment_responses');
        Schema::dropIfExists('assessment_drafts');
        Schema::dropIfExists('assessment_assignments');
        Schema::table('period_employees', function (Blueprint $table): void {
            $table->dropUnique('participant_id_period_unique');
        });
        Schema::dropIfExists('reviewer_issuances');
        Schema::dropIfExists('reviewer_recipients');
        Schema::dropIfExists('reviewer_accounts');
    }
};
