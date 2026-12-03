<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_result_id')->constrained()->cascadeOnDelete();
            $table->foreignId('discovered_api_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('severity', 20);
            $table->string('classification', 50);
            $table->decimal('confidence', 5, 2)->nullable();
            $table->string('status', 30)->default('open');
            $table->text('description')->nullable();
            $table->text('impact')->nullable();
            $table->text('recommendation')->nullable();
            $table->timestamps();

            $table->unique('assessment_result_id');
            $table->index(['discovered_api_id', 'severity']);
            $table->index(['status', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_findings');
    }
};
