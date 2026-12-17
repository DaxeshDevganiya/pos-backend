<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_change_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_user_id')->nullable();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->enum('entity', ['plan', 'plan_feature', 'feature', 'override', 'addon', 'subscription']);
            $table->unsignedBigInteger('entity_id');
            $table->enum('action', ['create', 'update', 'delete']);
            $table->json('before_json')->nullable();
            $table->json('after_json')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'created_at'], 'idx_fcl_tenant_created');
            $table->index(['entity', 'entity_id'], 'idx_fcl_entity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_change_logs');
    }
};
