<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id')->nullable();
            $table->enum('type', ['deleted_after_print', 'excess_cancellations', 'excess_discount', 'cash_mismatch', 'low_stock', 'supplier_due', 'tab_overdue']);
            $table->enum('severity', ['info', 'warning', 'critical'])->default('warning');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ref_type', 30)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('message', 500);
            $table->json('data')->nullable();
            $table->boolean('sent_whatsapp')->default(0);
            $table->timestamp('acknowledged_at')->nullable();
            $table->date('business_date');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'business_date'], 'idx_alert_tenant_date');
            $table->index(['tenant_id', 'type', 'business_date'], 'idx_alert_type_date');
            $table->index(['tenant_id', 'user_id', 'business_date'], 'idx_alert_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
