<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_item_addons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('bill_item_id');
            $table->unsignedBigInteger('addon_id');
            $table->string('name_snapshot', 80);
            $table->decimal('price', 12, 2);
            $table->index(['bill_item_id'], 'idx_bia_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_item_addons');
    }
};
