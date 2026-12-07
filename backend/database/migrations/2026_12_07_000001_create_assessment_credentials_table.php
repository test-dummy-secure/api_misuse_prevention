<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 150);
            $table->string('auth_type', 40); // api_key_header|bearer|basic|custom_header
            $table->string('header_name', 100)->nullable();
            $table->text('secret'); // encrypted cast
            $table->string('secret_hint', 16)->nullable();
            $table->text('description')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'environment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_credentials');
    }
};
