<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_result_followups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aggregate_result_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('employee_result_followups')->exists()) {
            throw new RuntimeException('Rollback akan menghilangkan tindak lanjut administratif. Pulihkan cadangan sebelum peningkatan.');
        }
        Schema::dropIfExists('employee_result_followups');
    }
};
