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
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku', 64);
            $table->string('product_name', 255);
            $table->decimal('unit_price', 18, 2);
            $table->decimal('unit_discount', 18, 2)->default(0);
            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 18, 2);
            $table->unsignedInteger('returned_quantity')->default(0);
            $table->unsignedBigInteger('referral_attribution_id')->nullable();
            $table->unsignedBigInteger('commission_rule_id')->nullable();
            $table->string('commission_type', 16)->nullable();
            $table->decimal('commission_rate_percent', 5, 2)->nullable();
            $table->decimal('commission_base_amount', 18, 2)->nullable();
            $table->decimal('commission_unit_amount', 18, 2)->nullable();
            $table->string('commission_amount_source', 16)->nullable();
            $table->unsignedBigInteger('commission_exchange_rate_id')->nullable();
            $table->decimal('commission_exchange_rate', 18, 8)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['order_id'], 'idx_order_items_order');
            $table->index(['product_id'], 'idx_order_items_product');
            $table->foreign('order_id')->references('id')->on('orders');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('referral_attribution_id')->references('id')->on('referral_attributions');
            $table->foreign('commission_rule_id')->references('id')->on('product_commission_rules');
            $table->foreign('commission_exchange_rate_id')->references('id')->on('exchange_rates');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_1` CHECK (quantity > 0)');
        DB::statement('ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_2` CHECK (unit_price >= 0 AND unit_discount >= 0 AND unit_discount <= unit_price)');
        DB::statement('ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_3` CHECK (line_total = (unit_price - unit_discount) * quantity)');
        DB::statement('ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_4` CHECK (returned_quantity <= quantity)');
        DB::statement("ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_5` CHECK (commission_type IS NULL OR commission_type IN ('fixed','percentage'))");
        DB::statement("ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_6` CHECK (commission_amount_source IS NULL OR commission_amount_source IN ('base','manual','converted','percentage'))");
        DB::statement("ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_7` CHECK ((commission_type IS NULL AND commission_rule_id IS NULL AND commission_unit_amount IS NULL AND commission_rate_percent IS NULL AND commission_base_amount IS NULL) OR (commission_type = 'fixed' AND commission_rule_id IS NOT NULL AND commission_unit_amount IS NOT NULL AND commission_rate_percent IS NULL) OR (commission_type = 'percentage' AND commission_rule_id IS NOT NULL AND commission_unit_amount IS NOT NULL AND commission_rate_percent IS NOT NULL AND commission_base_amount IS NOT NULL))");
        DB::statement('ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_8` CHECK (commission_type IS NULL OR referral_attribution_id IS NOT NULL)');
        DB::statement('ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_9` CHECK (commission_unit_amount IS NULL OR commission_unit_amount >= 0)');
        DB::statement("ALTER TABLE `order_items` ADD CONSTRAINT `order_items_chk_10` CHECK (commission_exchange_rate_id IS NULL OR commission_type = 'fixed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
