<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('client_uuid', 36);
            $table->string('name', 120)->nullable();
            $table->string('phone', 20);
            $table->enum('type', ['walk_in', 'regular', 'office', 'hostel', 'other'])->default('walk_in');
            $table->string('gstin', 15)->nullable();
            $table->boolean('tab_enabled')->default(0);
            $table->decimal('credit_limit', 12, 2)->nullable();
            $table->decimal('tab_balance', 12, 2)->default(0);
            $table->integer('loyalty_points')->default(0);
            $table->unsignedInteger('visit_count')->default(0);
            $table->timestamp('last_visit_at')->nullable();
            $table->boolean('whatsapp_opt_in')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'phone'], 'uq_cust_phone');
            $table->unique(['tenant_id', 'client_uuid'], 'uq_cust_uuid');
            $table->index(['tenant_id', 'tab_enabled', 'tab_balance'], 'idx_cust_tab');
            $table->index(['tenant_id', 'last_visit_at'], 'idx_cust_last_visit');
            $table->index(['tenant_id', 'updated_at'], 'idx_cust_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
