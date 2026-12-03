<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_api_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('discovered_api_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30)->default('pending');
            $table->timestamps();

            $table->unique(['assessment_run_id', 'discovered_api_id'], 'assessment_api_items_run_api_unique');
            $table->index(['discovered_api_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_api_items');
    }
};
