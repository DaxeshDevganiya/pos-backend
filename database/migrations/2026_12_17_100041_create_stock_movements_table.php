<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->enum('type', ['purchase', 'sale', 'wastage', 'adjustment', 'transfer']);
            $table->decimal('qty', 12, 3);
            $table->string('ref_type', 30)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->date('business_date');
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'outlet_id', 'ingredient_id', 'business_date'], 'idx_sm_ing_date');
            $table->index(['ref_type', 'ref_id'], 'idx_sm_ref');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
