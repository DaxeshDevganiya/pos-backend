<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_scans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->enum('source', ['ocr', 'ai']);
            $table->enum('status', ['uploaded', 'processing', 'review', 'confirmed', 'failed']);
            $table->json('image_paths');
            $table->decimal('ocr_confidence', 5, 2)->nullable();
            $table->json('draft')->nullable();
            $table->unsignedSmallInteger('items_created')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'created_at'], 'idx_scan_tenant_created');
            $table->index(['status', 'created_at'], 'idx_scan_status_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_scans');
    }
};
