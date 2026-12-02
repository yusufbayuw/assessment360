<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_assignments', function (Blueprint $table): void {
            $table->unsignedInteger('reviewed_revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assessment_assignments', function (Blueprint $table): void {
            $table->dropColumn('reviewed_revision');
        });
    }
};
