<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_settings', function (Blueprint $table): void {
            $table->boolean('letter_show_assessed_employees')->default(false);
        });
        Schema::create('reviewer_letter_secrets', function (Blueprint $table): void {
            $table->foreignId('reviewer_account_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('ciphertext');
        });
    }

    public function down(): void
    {
        if (DB::table('reviewer_letter_secrets')->exists()
            || DB::table('application_settings')->where('letter_show_assessed_employees', true)->exists()) {
            throw new RuntimeException('Rollback akan menghilangkan kredensial surat atau pengaturan dokumen. Gunakan versi kompatibel.');
        }

        Schema::dropIfExists('reviewer_letter_secrets');
        Schema::table('application_settings', function (Blueprint $table): void {
            $table->dropColumn('letter_show_assessed_employees');
        });
    }
};
