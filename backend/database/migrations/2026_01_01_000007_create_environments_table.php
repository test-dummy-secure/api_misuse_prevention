<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('slug', 120);
            $table->string('base_url', 500)->nullable();
            $table->text('description')->nullable();
            $table->string('approval_status', 30)->default('pending');
            $table->boolean('allow_active_testing')->default(false);
            $table->string('risk_level', 20)->default('unknown');
            $table->timestamps();

            $table->unique(['project_id', 'slug']);
            $table->index(['project_id', 'approval_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environments');
    }
};
