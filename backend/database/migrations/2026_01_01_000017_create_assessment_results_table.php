<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_api_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('security_test_definition_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 30);
            $table->string('severity', 20)->nullable();
            $table->string('finding_classification', 50)->nullable();
            $table->text('summary')->nullable();
            $table->text('impact')->nullable();
            $table->text('recommendation')->nullable();
            $table->json('raw_result')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->unique(['assessment_api_item_id', 'security_test_definition_id'], 'assessment_results_item_definition_unique');
            $table->index(['assessment_run_id', 'status']);
            $table->index(['assessment_api_item_id', 'status']);
            $table->index('severity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_results');
    }
};
