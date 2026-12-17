<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 150);
            $table->string('code', 10);
            $table->string('address', 500)->nullable();
            $table->string('gstin', 15)->nullable();
            $table->string('fssai_no', 20)->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'code'], 'uq_outlet_code');
            $table->foreign('tenant_id', 'fk_outlet_tenant')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlets');
    }
};
