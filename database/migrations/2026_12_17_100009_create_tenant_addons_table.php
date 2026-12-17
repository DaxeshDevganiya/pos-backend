<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_addons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('feature_id');
            $table->decimal('price', 12, 2)->default(0);
            $table->enum('billing', ['monthly', 'yearly', 'one_time', 'free']);
            $table->unsignedInteger('limit_value')->nullable();
            $table->enum('status', ['trial', 'active', 'cancelled'])->default('active');
            $table->dateTime('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'feature_id'], 'uq_addon_tenant_feature');
            $table->index(['status', 'ends_at'], 'idx_addon_status_ends');
            $table->foreign('tenant_id', 'fk_addon_tenant')->references('id')->on('tenants');
            $table->foreign('feature_id', 'fk_addon_feature')->references('id')->on('features');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_addons');
    }
};
