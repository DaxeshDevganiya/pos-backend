<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_stock', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->decimal('qty_on_hand', 12, 3)->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'outlet_id', 'ingredient_id'], 'uq_stock');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_stock');
    }
};
