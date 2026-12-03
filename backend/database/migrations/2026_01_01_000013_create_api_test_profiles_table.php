<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_test_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discovered_api_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('profile');
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_test_profiles');
    }
};
