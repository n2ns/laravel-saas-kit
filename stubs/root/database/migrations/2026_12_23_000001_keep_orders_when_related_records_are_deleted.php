<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['plan_id']);
            $table->dropForeign(['gateway_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->unsignedBigInteger('plan_id')->nullable()->change();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->nullOnDelete();
            $table->foreign('gateway_id')->references('id')->on('payment_gateways')->restrictOnDelete();
        });
    }

    /**
     * The columns stay nullable: orders may already have lost their user or plan.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['plan_id']);
            $table->dropForeign(['gateway_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->cascadeOnDelete();
            $table->foreign('gateway_id')->references('id')->on('payment_gateways')->cascadeOnDelete();
        });
    }
};
