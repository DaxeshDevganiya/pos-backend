<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('plan_id');
            $table->enum('billing_cycle', ['monthly', 'yearly'])->default('monthly');
            $table->enum('status', ['trial', 'active', 'past_due', 'expired', 'cancelled']);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->string('autopay_mandate_id', 120)->nullable();
            $table->enum('autopay_status', ['none', 'pending', 'active', 'revoked'])->default('none');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'status'], 'idx_sub_tenant_status');
            $table->index(['status', 'current_period_end'], 'idx_sub_status_period_end');
            $table->index(['status', 'trial_ends_at'], 'idx_sub_status_trial_end');
            $table->foreign('tenant_id', 'fk_sub_tenant')->references('id')->on('tenants');
            $table->foreign('plan_id', 'fk_sub_plan')->references('id')->on('plans');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
