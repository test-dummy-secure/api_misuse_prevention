<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discovered_apis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('gateway_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_resource_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_route_id', 191);
            $table->string('name', 255)->nullable();
            $table->string('path', 512)->nullable();
            $table->json('methods');
            $table->string('service_name', 191)->nullable();
            $table->string('service_id', 191)->nullable();
            $table->json('upstream')->nullable();
            $table->json('plugins')->nullable();
            $table->json('labels')->nullable();
            $table->json('hosts')->nullable();
            $table->text('description')->nullable();
            $table->string('exposure', 20)->default('unknown');
            $table->string('status', 40)->default('active');
            $table->string('checksum', 64)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('first_discovered_at');
            $table->timestamp('last_discovered_at');
            $table->timestamp('last_updated_at')->nullable();
            $table->boolean('removed_from_gateway')->default(false);
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway_connection_id', 'external_route_id'], 'discovered_apis_connection_external_unique');
            $table->index(['project_id', 'status']);
            $table->index(['environment_id', 'status']);
            $table->index(['gateway_connection_id', 'status']);
            $table->index('exposure');
            $table->index('path');
            $table->index('removed_from_gateway');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discovered_apis');
    }
};
