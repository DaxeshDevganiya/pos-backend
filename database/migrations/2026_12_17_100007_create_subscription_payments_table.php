<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('subscription_id');
            $table->decimal('amount', 12, 2);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->enum('status', ['created', 'paid', 'failed', 'refunded']);
            $table->string('gateway', 30);
            $table->string('gateway_payment_id', 120)->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->timestamp('paid_at')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['gateway', 'gateway_payment_id'], 'uq_subpay_gateway');
            $table->index(['tenant_id', 'created_at'], 'idx_subpay_tenant_created');
            $table->index(['status', 'created_at'], 'idx_subpay_status_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
