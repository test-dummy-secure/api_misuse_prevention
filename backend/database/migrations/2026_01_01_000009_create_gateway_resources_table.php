<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_connection_id')->constrained()->cascadeOnDelete();
            $table->string('resource_type', 30);
            $table->string('external_id', 191);
            $table->json('payload');
            $table->string('checksum', 64);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway_connection_id', 'resource_type', 'external_id'], 'gateway_resources_connection_type_external_unique');
            $table->index(['gateway_connection_id', 'resource_type']);
            $table->index('removed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_resources');
    }
};
