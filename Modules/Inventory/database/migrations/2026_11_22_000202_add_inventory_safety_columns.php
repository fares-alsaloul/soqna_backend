<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// P10 change request on P02 (approved by the owner on 2026-11-22):
// - one reservation per order item (idempotent reserve), and an idempotency key for other movements;
// - balances after each movement (the "before" values follow from the quantity and type);
// - warehouse priority for the reservation policy;
// - optional reorder level per product and warehouse (StockLow event).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->smallInteger('priority')->default(100)->after('city');
        });

        Schema::table('product_stock', function (Blueprint $table) {
            $table->unsignedInteger('reorder_level')->nullable()->after('quantity_reserved');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->integer('on_hand_after')->after('quantity');
            $table->integer('reserved_after')->after('on_hand_after');
            $table->string('idempotency_key', 100)->nullable()->unique()->after('reference_id');
        });

        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->unique('order_item_id', 'uq_stock_reservations_order_item');
        });
    }

    public function down(): void
    {
        Schema::table('stock_reservations', function (Blueprint $table) {
            // The foreign key needs an index on order_item_id: add a plain one before dropping the unique.
            $table->index('order_item_id', 'idx_stock_reservations_order_item');
            $table->dropUnique('uq_stock_reservations_order_item');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['on_hand_after', 'reserved_after', 'idempotency_key']);
        });

        Schema::table('product_stock', function (Blueprint $table) {
            $table->dropColumn('reorder_level');
        });

        Schema::table('warehouses', function (Blueprint $table) {
            $table->dropColumn('priority');
        });
    }
};
