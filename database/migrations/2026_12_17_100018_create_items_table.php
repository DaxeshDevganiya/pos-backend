<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('category_id');
            $table->string('name', 150);
            $table->string('short_code', 20)->nullable();
            $table->decimal('price', 12, 2);
            $table->unsignedBigInteger('tax_rate_id')->nullable();
            $table->string('hsn_sac', 10)->nullable();
            $table->boolean('is_veg')->nullable();
            $table->boolean('has_variants')->default(0);
            $table->boolean('track_stock')->default(0);
            $table->boolean('is_active')->default(1);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_item_uuid');
            $table->index(['tenant_id', 'category_id', 'sort'], 'idx_item_tenant_cat');
            $table->index(['tenant_id', 'updated_at'], 'idx_item_tenant_updated');
            $table->fullText(['name', 'short_code'], 'ft_item_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
    }
};
