<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('ingredient_id');
            $table->decimal('qty', 12, 3);
            $table->unique(['tenant_id', 'item_id', 'variant_id', 'ingredient_id'], 'uq_recipe');
            $table->index(['tenant_id', 'ingredient_id'], 'idx_recipe_ing');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_items');
    }
};
