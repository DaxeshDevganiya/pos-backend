<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->char('bill_client_uuid', 36);
            $table->unsignedBigInteger('user_id');
            $table->enum('action', ['item_removed', 'cancelled', 'deleted_after_print', 'discount', 'price_override', 'reprint', 'refund', 'payment_changed']);
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('reason', 255)->nullable();
            $table->json('meta')->nullable();
            $table->dateTime('occurred_at');
            $table->date('business_date');
            $table->timestamp('created_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_be_uuid');
            $table->index(['tenant_id', 'bill_client_uuid'], 'idx_be_bill_uuid');
            $table->index(['tenant_id', 'action', 'business_date'], 'idx_be_action_date');
            $table->index(['tenant_id', 'user_id', 'business_date'], 'idx_be_user_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_events');
    }
};
