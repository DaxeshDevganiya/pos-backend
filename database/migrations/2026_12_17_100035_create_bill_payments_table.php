<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bill_id');
            $table->char('client_uuid', 36);
            $table->enum('mode', ['cash', 'upi', 'card', 'tab', 'other']);
            $table->decimal('amount', 12, 2);
            $table->string('reference', 120)->nullable();
            $table->date('business_date');
            $table->timestamp('created_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_bp_uuid');
            $table->index(['bill_id'], 'idx_bp_bill');
            $table->index(['tenant_id', 'mode', 'business_date'], 'idx_bp_mode_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payments');
    }
};
