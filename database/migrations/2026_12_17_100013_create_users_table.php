<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id')->nullable();
            $table->string('name', 120);
            $table->string('phone', 20)->nullable();
            $table->string('email', 190)->nullable();
            $table->enum('role', ['owner', 'manager', 'cashier', 'kitchen', 'ca']);
            $table->string('pin_hash', 255)->nullable();
            $table->string('password', 255)->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('last_login_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'phone'], 'uq_users_tenant_phone');
            $table->index(['tenant_id', 'role'], 'idx_users_tenant_role');
            $table->foreign('tenant_id', 'fk_users_tenant')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
