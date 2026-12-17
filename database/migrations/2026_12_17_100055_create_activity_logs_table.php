<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('outlet_id')->nullable();
            $table->enum('actor_type', ['user', 'device', 'admin', 'system']);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event', 60);
            $table->string('entity', 40)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('data')->nullable();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'created_at'], 'idx_al_tenant_created');
            $table->index(['tenant_id', 'event', 'created_at'], 'idx_al_tenant_event');
            $table->index(['tenant_id', 'actor_id', 'created_at'], 'idx_al_tenant_actor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
