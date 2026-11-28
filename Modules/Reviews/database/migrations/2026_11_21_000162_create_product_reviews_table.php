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
        Schema::create('product_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('order_item_id')->unique();
            $table->unsignedTinyInteger('rating');
            $table->string('comment', 2000)->nullable();
            $table->string('status', 10)->default('visible');
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['product_id', 'status', 'created_at'], 'idx_reviews_product');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('order_item_id')->references('id')->on('order_items');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `product_reviews` ADD CONSTRAINT `product_reviews_chk_1` CHECK (rating BETWEEN 1 AND 5)');
        DB::statement("ALTER TABLE `product_reviews` ADD CONSTRAINT `product_reviews_chk_2` CHECK (status IN ('visible','hidden'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('product_reviews');
    }
};
