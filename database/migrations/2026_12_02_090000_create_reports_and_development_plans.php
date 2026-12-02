<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('type', 30);
            $table->string('format', 10);
            $table->string('status', 12)->default('queued');
            $table->json('parameters');
            $table->string('failure_code', 30)->nullable();
            $table->dateTime('expires_at');
            $table->timestamps();
            $table->index(['status', 'expires_at']);
            $table->index(['requested_by', 'created_at']);
        });

        Schema::create('development_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('period_employee_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->text('objective');
            $table->json('activities');
            $table->date('target_date');
            $table->string('status', 20)->default('planned')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('development_plans');
        Schema::dropIfExists('report_exports');
    }
};
