<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->dateTime('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
        });

        Schema::create('aggregate_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('period_employee_id');
            $table->char('comparability_key', 64);
            $table->char('checksum', 64);
            $table->json('report');
            $table->timestamp('created_at');
            $table->foreign(['period_employee_id', 'assessment_period_id'], 'result_participant_period_fk')
                ->references(['id', 'assessment_period_id'])->on('period_employees')->restrictOnDelete();
            $table->unique(['assessment_period_id', 'period_employee_id'], 'period_participant_snapshot');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aggregate_results');
        Schema::table('assessment_periods', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('published_by');
            $table->dropColumn('published_at');
        });
    }
};
