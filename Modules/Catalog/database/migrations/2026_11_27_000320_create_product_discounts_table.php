<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-165: a product discount is a lower YER price for a period. The old price is shown struck through.
 * Rows are never deleted: stopping a discount early records stopped_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->decimal('sale_amount_yer', 18, 2);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('stopped_at')->nullable();
            $table->unsignedBigInteger('stopped_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at');
            $table->index(['product_id', 'starts_at'], 'idx_product_discounts_product_start');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('created_by')->references('id')->on('users');
            $table->foreign('stopped_by')->references('id')->on('users');
        });

        DB::statement('ALTER TABLE `product_discounts` ADD CONSTRAINT `product_discounts_chk_1` CHECK (sale_amount_yer > 0)');
        DB::statement('ALTER TABLE `product_discounts` ADD CONSTRAINT `product_discounts_chk_2` CHECK (ends_at IS NULL OR ends_at > starts_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_discounts');
    }
};
