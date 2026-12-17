<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_summaries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->date('business_date');
            $table->unsignedInteger('bills_count')->default(0);
            $table->decimal('gross_sales', 14, 2)->default(0);
            $table->decimal('discounts', 14, 2)->default(0);
            $table->decimal('tax_total', 14, 2)->default(0);
            $table->decimal('net_sales', 14, 2)->default(0);
            $table->decimal('cash_sales', 14, 2)->default(0);
            $table->decimal('upi_sales', 14, 2)->default(0);
            $table->decimal('card_sales', 14, 2)->default(0);
            $table->decimal('tab_sales', 14, 2)->default(0);
            $table->decimal('expenses', 14, 2)->default(0);
            $table->decimal('est_profit', 14, 2)->default(0);
            $table->unsignedInteger('cancelled_count')->default(0);
            $table->decimal('cancelled_value', 14, 2)->default(0);
            $table->decimal('avg_bill_value', 12, 2)->default(0);
            $table->json('hourly_sales')->nullable();
            $table->json('top_items')->nullable();
            $table->timestamp('recalculated_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'outlet_id', 'business_date'], 'uq_ds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_summaries');
    }
};
