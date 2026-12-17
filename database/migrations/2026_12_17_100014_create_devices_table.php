<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->string('device_code', 10);
            $table->char('device_uuid', 36);
            $table->string('model', 120)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->string('fcm_token', 255)->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['device_uuid'], 'uq_device_uuid');
            $table->unique(['tenant_id', 'device_code'], 'uq_device_code');
            $table->index(['tenant_id', 'outlet_id'], 'idx_device_outlet');
            $table->foreign('tenant_id', 'fk_device_tenant')->references('id')->on('tenants');
            $table->foreign('outlet_id', 'fk_device_outlet')->references('id')->on('outlets');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
