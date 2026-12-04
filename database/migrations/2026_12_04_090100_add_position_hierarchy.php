<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->constrained('positions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('positions')->whereNotNull('parent_id')->exists()) {
            throw new RuntimeException('Rollback would discard position hierarchy. Restore a verified pre-upgrade backup instead.');
        }

        Schema::table('positions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
