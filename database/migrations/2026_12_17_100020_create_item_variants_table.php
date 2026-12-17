<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('item_id');
            $table->string('label', 60);
            $table->decimal('price', 12, 2);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_var_uuid');
            $table->index(['item_id'], 'idx_var_item');
            $table->index(['tenant_id', 'updated_at'], 'idx_var_tenant_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_variants');
    }
};
