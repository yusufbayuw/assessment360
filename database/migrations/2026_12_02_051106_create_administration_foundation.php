<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 32)->nullable()->index();
            $table->boolean('active')->default(true);
        });

        Schema::create('organizational_units', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->foreignId('parent_id')->nullable()->constrained('organizational_units')->restrictOnDelete();
            $table->string('type', 80);
            $table->boolean('active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('positions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('category', 100);
            $table->unsignedSmallInteger('level');
            $table->boolean('active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_number', 50)->unique();
            $table->string('full_name')->index();
            $table->foreignId('organizational_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('position_id')->constrained()->restrictOnDelete();
            $table->foreignId('supervisor_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('employment_status', 80);
            $table->string('photo_path')->nullable();
            $table->boolean('active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('reviewer_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->boolean('is_self')->default(false);
            $table->boolean('active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('application_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('organization_name');
            $table->string('application_name');
            $table->string('timezone', 64)->default('Asia/Jakarta');
            $table->string('locale', 10)->default('id');
            $table->string('primary_color', 7)->default('#087E75');
            $table->string('logo_path')->nullable();
            $table->string('favicon_path')->nullable();
            $table->text('organization_address')->nullable();
            $table->text('letterhead')->nullable();
            $table->text('instructions')->nullable();
            $table->text('confidentiality_notice')->nullable();
            $table->string('document_prefix', 40)->default('A360');
            $table->string('signatory')->nullable();
            $table->unsignedSmallInteger('draft_retention_days')->default(30);
            $table->unsignedSmallInteger('export_retention_hours')->default(24);
            $table->json('enabled_modules')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event', 100)->index();
            $table->string('subject_type', 100);
            $table->string('subject_id', 64)->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
        Schema::dropIfExists('application_settings');
        Schema::dropIfExists('reviewer_categories');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('positions');
        Schema::dropIfExists('organizational_units');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'active']);
        });
    }
};
