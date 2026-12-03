<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_test_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('name', 200);
            $table->string('category', 60);
            $table->text('description')->nullable();
            $table->json('owasp_refs')->nullable();
            $table->json('applicability')->nullable();
            $table->string('severity_default', 20)->default('Medium');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['category', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_test_definitions');
    }
};
