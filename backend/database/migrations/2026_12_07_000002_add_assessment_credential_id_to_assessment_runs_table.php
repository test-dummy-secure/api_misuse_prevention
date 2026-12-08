<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_runs', function (Blueprint $table) {
            $table->foreignId('assessment_credential_id')
                ->nullable()
                ->after('environment_id')
                ->constrained('assessment_credentials')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assessment_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assessment_credential_id');
        });
    }
};
