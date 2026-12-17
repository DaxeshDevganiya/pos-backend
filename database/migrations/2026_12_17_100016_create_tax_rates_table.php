<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 60);
            $table->decimal('rate', 5, 2);
            $table->boolean('is_inclusive')->default(0);
            $table->boolean('is_default')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->index(['tenant_id', 'updated_at'], 'idx_tax_tenant_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rates');
    }
};
