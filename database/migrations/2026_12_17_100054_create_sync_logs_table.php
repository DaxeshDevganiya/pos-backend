<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('device_id');
            $table->enum('direction', ['push', 'pull']);
            $table->unsignedInteger('records_in')->default(0);
            $table->unsignedInteger('records_ok')->default(0);
            $table->unsignedInteger('records_failed')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('errors')->nullable();
            $table->string('app_version', 20)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'created_at'], 'idx_sl_tenant_created');
            $table->index(['device_id', 'created_at'], 'idx_sl_device_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_logs');
    }
};
