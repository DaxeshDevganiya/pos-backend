<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ca_exports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->enum('format', ['xlsx', 'tally_xml', 'csv']);
            $table->string('file_path', 255)->nullable();
            $table->enum('status', ['queued', 'ready', 'failed']);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant_id', 'period_start'], 'idx_cae_tenant_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ca_exports');
    }
};
