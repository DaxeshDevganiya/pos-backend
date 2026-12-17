<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('supplier_bill_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->enum('mode', ['cash', 'upi', 'bank', 'other']);
            $table->string('reference', 120)->nullable();
            $table->date('paid_on');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'supplier_id', 'paid_on'], 'idx_spay_supplier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payments');
    }
};
