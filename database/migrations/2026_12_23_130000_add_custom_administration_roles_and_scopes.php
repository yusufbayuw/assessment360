<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_admin_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->json('permissions');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('custom_admin_role_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('scope_unit_id')->nullable()->constrained('organizational_units')->restrictOnDelete();
            $table->boolean('scope_include_subunits')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('custom_admin_roles')->exists() || DB::table('users')->whereNotNull('scope_unit_id')->exists()) {
            throw new RuntimeException('Rollback menghapus kebijakan akses. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('custom_admin_role_id');
            $table->dropConstrainedForeignId('scope_unit_id');
            $table->dropColumn('scope_include_subunits');
        });
        Schema::dropIfExists('custom_admin_roles');
    }
};
