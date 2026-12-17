<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->enum('type', ['charge', 'payment', 'adjustment']);
            $table->decimal('amount', 12, 2);
            $table->enum('mode', ['cash', 'upi', 'card', 'bank', 'other'])->nullable();
            $table->string('reference', 120)->nullable();
            $table->date('entry_date');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'customer_id', 'entry_date'], 'idx_cl_customer_date');
            $table->index(['tenant_id', 'entry_date'], 'idx_cl_tenant_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_ledger');
    }
};
