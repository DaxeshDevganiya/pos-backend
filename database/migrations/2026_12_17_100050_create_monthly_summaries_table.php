<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_summaries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->char('month', 7);
            $table->decimal('net_sales', 14, 2)->default(0);
            $table->decimal('expenses', 14, 2)->default(0);
            $table->json('expenses_by_cat')->nullable();
            $table->decimal('est_profit', 14, 2)->default(0);
            $table->json('output_gst')->nullable();
            $table->decimal('input_gst', 14, 2)->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'outlet_id', 'month'], 'uq_ms');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_summaries');
    }
};
