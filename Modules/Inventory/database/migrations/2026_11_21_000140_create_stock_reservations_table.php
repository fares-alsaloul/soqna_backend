<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Generated from docs/database/reference-schema.sql (P02, approved). Do not edit by hand:
// schema changes go through a change request and a new migration.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedInteger('quantity');
            $table->string('status', 16)->default('active');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('released_at')->nullable();
            $table->dateTime('consumed_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['status', 'expires_at'], 'idx_reservations_active');
            $table->foreign('order_item_id')->references('id')->on('order_items');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `stock_reservations` ADD CONSTRAINT `stock_reservations_chk_1` CHECK (quantity > 0)');
        DB::statement("ALTER TABLE `stock_reservations` ADD CONSTRAINT `stock_reservations_chk_2` CHECK (status IN ('active','released','consumed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
    }
};
