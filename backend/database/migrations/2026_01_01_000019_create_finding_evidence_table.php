<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finding_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('security_finding_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_result_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 60);
            $table->json('redacted_request')->nullable();
            $table->json('redacted_response')->nullable();
            $table->json('metadata')->nullable();
            $table->string('artifact_path', 1024)->nullable();
            $table->timestamps();

            $table->index('security_finding_id');
            $table->index('assessment_result_id');
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finding_evidence');
    }
};
