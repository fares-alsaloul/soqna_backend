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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('status', 20);
            $table->string('payment_method', 20);
            $table->char('currency', 3);
            $table->string('locale', 8);
            $table->decimal('items_subtotal', 18, 2);
            $table->decimal('discount_amount', 18, 2)->default(0);
            $table->decimal('delivery_fee', 18, 2);
            $table->decimal('grand_total', 18, 2);
            $table->unsignedBigInteger('delivery_zone_id');
            $table->unsignedBigInteger('customer_confirmed_by')->nullable();
            $table->dateTime('customer_confirmed_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->dateTime('placed_at');
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['user_id', 'placed_at'], 'idx_orders_user');
            $table->index(['status', 'placed_at'], 'idx_orders_status');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('locale')->references('code')->on('languages');
            $table->foreign('delivery_zone_id')->references('id')->on('delivery_zones');
            $table->foreign('customer_confirmed_by')->references('id')->on('users');
            $table->foreign('cancelled_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `orders` ADD CONSTRAINT `orders_chk_1` CHECK (status IN ('pending_payment','confirmed','preparing','shipped','delivered','cancelled','delivery_refused'))");
        DB::statement("ALTER TABLE `orders` ADD CONSTRAINT `orders_chk_2` CHECK (payment_method IN ('cod','wallet_transfer'))");
        DB::statement('ALTER TABLE `orders` ADD CONSTRAINT `orders_chk_3` CHECK (items_subtotal >= 0 AND discount_amount >= 0 AND delivery_fee >= 0)');
        DB::statement('ALTER TABLE `orders` ADD CONSTRAINT `orders_chk_4` CHECK (discount_amount <= items_subtotal)');
        DB::statement('ALTER TABLE `orders` ADD CONSTRAINT `orders_chk_5` CHECK (grand_total = items_subtotal - discount_amount + delivery_fee)');
        DB::statement("ALTER TABLE `orders` ADD CONSTRAINT `orders_chk_6` CHECK (status <> 'cancelled' OR cancelled_at IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
