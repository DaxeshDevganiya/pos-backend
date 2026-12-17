<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('combos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('component_item_id');
            $table->unsignedBigInteger('component_variant_id')->nullable();
            $table->decimal('qty', 12, 3)->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'item_id'], 'idx_combo_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('combos');
    }
};
