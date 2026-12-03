<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('format', 20);
            $table->string('path', 1024);
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->index(['project_id', 'format']);
            $table->index('generated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_reports');
    }
};
