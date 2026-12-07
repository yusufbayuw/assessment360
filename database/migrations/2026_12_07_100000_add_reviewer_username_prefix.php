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
            $table->string('reviewer_username_prefix', 7)->default('RV');
        });
    }

    public function down(): void
    {
        // Older application versions accept only RV usernames.
        if (DB::table('reviewer_accounts')->where('username', 'not like', 'RV-%')->exists()
            || DB::table('application_settings')->where('reviewer_username_prefix', '!=', 'RV')->exists()) {
            throw new RuntimeException('Rollback would discard a configured prefix or make existing reviewer accounts unusable. Use a compatible application version.');
        }

        Schema::table('application_settings', function (Blueprint $table): void {
            $table->dropColumn('reviewer_username_prefix');
        });
    }
};
