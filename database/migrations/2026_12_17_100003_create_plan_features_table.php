<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_features', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('feature_id');
            $table->boolean('enabled')->default(0);
            $table->unsignedInteger('limit_value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['plan_id', 'feature_id'], 'uq_plan_feature');
            $table->index(['feature_id'], 'idx_pf_feature');
            $table->foreign('plan_id', 'fk_pf_plan')->references('id')->on('plans');
            $table->foreign('feature_id', 'fk_pf_feature')->references('id')->on('features');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_features');
    }
};
