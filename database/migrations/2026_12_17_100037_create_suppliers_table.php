<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 150);
            $table->string('phone', 20)->nullable();
            $table->string('gstin', 15)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->decimal('balance_due', 12, 2)->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->index(['tenant_id', 'name'], 'idx_sup_tenant_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
