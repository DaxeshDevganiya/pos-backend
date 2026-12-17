<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_feature_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('feature_id');
            $table->boolean('enabled');
            $table->unsignedInteger('limit_value')->nullable();
            $table->enum('reason', ['grandfathered', 'promo', 'support', 'requested', 'other']);
            $table->string('note', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'feature_id'], 'uq_override_tenant_feature');
            $table->index(['expires_at'], 'idx_override_expires');
            $table->foreign('tenant_id', 'fk_ovr_tenant')->references('id')->on('tenants');
            $table->foreign('feature_id', 'fk_ovr_feature')->references('id')->on('features');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_feature_overrides');
    }
};
