<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->unsignedBigInteger('rule_id')->nullable();
            $table->integer('points');
            $table->string('reason', 120)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'customer_id', 'created_at'], 'idx_ll_customer');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_ledger');
    }
};
