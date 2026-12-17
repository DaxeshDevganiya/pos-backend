<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->string('label', 20);
            $table->unsignedTinyInteger('seats')->nullable();
            $table->char('qr_token', 32)->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'outlet_id', 'label'], 'uq_table_label');
            $table->unique(['qr_token'], 'uq_table_qr');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_tables');
    }
};
