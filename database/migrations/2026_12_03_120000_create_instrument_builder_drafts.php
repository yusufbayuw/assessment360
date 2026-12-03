<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instrument_versions', function (Blueprint $table): void {
            $table->json('builder_modes')->nullable();
        });

        Schema::create('instrument_builder_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('instrument_template_id')->constrained()->restrictOnDelete();
            $table->foreignId('instrument_version_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->char('base_checksum', 64)->nullable();
            $table->json('state');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instrument_builder_drafts');
        Schema::table('instrument_versions', function (Blueprint $table): void {
            $table->dropColumn('builder_modes');
        });
    }
};
