<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_runs', function (Blueprint $table) {
            // Additive: existing rows backfill to the current effective behaviour.
            $table->string('mode', 30)->default('safe_active')->after('status');
            $table->index('mode');
        });
    }

    public function down(): void
    {
        Schema::table('assessment_runs', function (Blueprint $table) {
            $table->dropIndex(['mode']);
            $table->dropColumn('mode');
        });
    }
};
