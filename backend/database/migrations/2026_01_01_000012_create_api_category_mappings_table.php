<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_category_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discovered_api_id')->constrained()->cascadeOnDelete();
            $table->foreignId('api_category_id')->constrained()->cascadeOnDelete();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->text('reasoning')->nullable();
            $table->string('source', 20)->default('auto');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['discovered_api_id', 'api_category_id'], 'api_category_mappings_api_category_unique');
            $table->index(['discovered_api_id', 'source']);
            $table->index('api_category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_category_mappings');
    }
};
