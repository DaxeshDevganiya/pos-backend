<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('outlet_id');
            $table->char('client_uuid', 36);
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->enum('mode', ['cash', 'upi', 'card', 'bank', 'credit'])->default('cash');
            $table->string('note', 255)->nullable();
            $table->enum('source', ['manual', 'voice', 'photo'])->default('manual');
            $table->string('photo_path', 255)->nullable();
            $table->decimal('gst_amount', 12, 2)->nullable();
            $table->date('business_date');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['tenant_id', 'client_uuid'], 'uq_exp_uuid');
            $table->index(['tenant_id', 'outlet_id', 'business_date'], 'idx_exp_outlet_date');
            $table->index(['tenant_id', 'category_id', 'business_date'], 'idx_exp_cat_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
