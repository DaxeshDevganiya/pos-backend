<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('client_uuid', 36);
            $table->string('name', 120);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->unsignedBigInteger('tax_rate_id')->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_cat_uuid');
            $table->index(['tenant_id', 'sort'], 'idx_cat_tenant_sort');
            $table->index(['tenant_id', 'updated_at'], 'idx_cat_tenant_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
