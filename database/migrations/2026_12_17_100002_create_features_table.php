<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('features', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->enum('type', ['boolean', 'limit'])->default('boolean');
            $table->enum('limit_period', ['none', 'day', 'month'])->default('none');
            $table->boolean('is_active')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['key'], 'uq_features_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('features');
    }
};
