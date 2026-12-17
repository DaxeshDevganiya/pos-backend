<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tab_statements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('opening', 12, 2);
            $table->decimal('charges', 12, 2);
            $table->decimal('payments', 12, 2);
            $table->decimal('closing', 12, 2);
            $table->string('pdf_path', 255)->nullable();
            $table->string('payment_link', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['tenant_id', 'customer_id', 'period_start'], 'uq_tab_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tab_statements');
    }
};
