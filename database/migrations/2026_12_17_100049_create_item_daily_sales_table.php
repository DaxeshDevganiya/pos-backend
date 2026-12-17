<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_daily_sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->date('business_date');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->decimal('qty', 12, 3)->default(0);
            $table->decimal('revenue', 14, 2)->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'outlet_id', 'business_date', 'item_id', 'variant_id'], 'uq_ids');
            $table->index(['tenant_id', 'item_id', 'business_date'], 'idx_ids_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_daily_sales');
    }
};
