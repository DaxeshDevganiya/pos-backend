<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bill_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('name_snapshot', 150);
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('line_total', 12, 2);
            $table->unsignedSmallInteger('kot_no')->nullable();
            $table->string('note', 255)->nullable();
            $table->date('business_date');
            $table->timestamp('created_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_bi_uuid');
            $table->index(['bill_id'], 'idx_bi_bill');
            $table->index(['tenant_id', 'item_id', 'business_date'], 'idx_bi_item_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_items');
    }
};
