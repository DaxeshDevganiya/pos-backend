<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('owner_name', 120);
            $table->string('phone', 20);
            $table->string('email', 190)->nullable();
            $table->string('gstin', 15)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('state', 80)->nullable();
            $table->string('timezone', 40)->default('Asia/Kolkata');
            $table->enum('language', ['en', 'hi'])->default('en');
            $table->enum('status', ['active', 'suspended', 'closed'])->default('active');
            $table->string('referred_by', 60)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['phone'], 'uq_tenants_phone');
            $table->index(['status', 'created_at'], 'idx_tenants_status_created');
            $table->index(['city'], 'idx_tenants_city');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
