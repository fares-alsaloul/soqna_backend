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
        Schema::create('product_stock', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->integer('quantity_on_hand')->default(0);
            $table->integer('quantity_reserved')->default(0);
            $table->dateTime('updated_at')->nullable();

            $table->primary(['product_id', 'warehouse_id']);
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `product_stock` ADD CONSTRAINT `product_stock_chk_1` CHECK (quantity_on_hand >= 0)');
        DB::statement('ALTER TABLE `product_stock` ADD CONSTRAINT `product_stock_chk_2` CHECK (quantity_reserved >= 0)');
        DB::statement('ALTER TABLE `product_stock` ADD CONSTRAINT `product_stock_chk_3` CHECK (quantity_reserved <= quantity_on_hand)');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_stock');
    }
};
