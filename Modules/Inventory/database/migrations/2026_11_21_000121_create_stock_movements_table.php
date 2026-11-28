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
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('movement_type', 32);
            $table->unsignedInteger('quantity');
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at');
            $table->index(['product_id', 'warehouse_id', 'created_at'], 'idx_stock_movements_product');
            $table->index(['reference_type', 'reference_id'], 'idx_stock_movements_ref');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `stock_movements` ADD CONSTRAINT `stock_movements_chk_1` CHECK (quantity > 0)');
        DB::statement("ALTER TABLE `stock_movements` ADD CONSTRAINT `stock_movements_chk_2` CHECK (movement_type IN ('stock_in','adjustment_in','adjustment_out','reservation', 'reservation_release','shipment_deduction','refused_return','return_restock'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
