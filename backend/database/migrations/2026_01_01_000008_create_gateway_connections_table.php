<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30)->default('apisix');
            $table->string('name', 150);
            $table->string('management_url', 500);
            $table->string('auth_type', 30)->default('api_key');
            $table->text('credentials')->nullable();
            $table->string('key_hint', 8)->nullable();
            $table->string('status', 30)->default('pending');
            $table->timestamp('last_sync_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'name']);
            $table->index(['project_id', 'status']);
            $table->index('environment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_connections');
    }
};
