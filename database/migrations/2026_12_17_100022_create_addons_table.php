<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('addon_group_id');
            $table->string('name', 80);
            $table->decimal('price', 12, 2)->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_addon_uuid');
            $table->index(['addon_group_id'], 'idx_addon_group');
            $table->index(['tenant_id', 'updated_at'], 'idx_addon_tenant_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addons');
    }
};
