<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id')->default(0);
            $table->string('key', 80);
            $table->json('value');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'outlet_id', 'key'], 'uq_setting');
            $table->index(['tenant_id', 'updated_at'], 'idx_setting_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};
