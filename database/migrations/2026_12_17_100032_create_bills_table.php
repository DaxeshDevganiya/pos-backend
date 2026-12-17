<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('user_id');
            $table->string('bill_no', 30);
            $table->enum('order_type', ['dine_in', 'takeaway', 'parcel', 'qr_order']);
            $table->unsignedBigInteger('table_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->enum('status', ['open', 'paid', 'tab', 'cancelled', 'refunded']);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->string('discount_reason', 120)->nullable();
            $table->decimal('tax_total', 12, 2)->default(0);
            $table->decimal('cgst', 12, 2)->default(0);
            $table->decimal('sgst', 12, 2)->default(0);
            $table->decimal('igst', 12, 2)->default(0);
            $table->decimal('round_off', 6, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->boolean('is_gst_bill')->default(0);
            $table->unsignedTinyInteger('print_count')->default(0);
            $table->dateTime('billed_at');
            $table->date('business_date');
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_bill_uuid');
            $table->unique(['tenant_id', 'outlet_id', 'bill_no'], 'uq_bill_no');
            $table->index(['tenant_id', 'outlet_id', 'business_date'], 'idx_bill_outlet_date');
            $table->index(['tenant_id', 'status', 'business_date'], 'idx_bill_status_date');
            $table->index(['tenant_id', 'customer_id', 'billed_at'], 'idx_bill_customer');
            $table->index(['tenant_id', 'user_id', 'business_date'], 'idx_bill_user_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bills');
    }
};
