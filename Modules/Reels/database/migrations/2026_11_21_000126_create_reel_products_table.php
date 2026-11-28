<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Generated from docs/database/reference-schema.sql (P02, approved). Do not edit by hand:
// schema changes go through a change request and a new migration.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reel_products', function (Blueprint $table) {
            $table->unsignedBigInteger('reel_id');
            $table->unsignedBigInteger('product_id');
            $table->boolean('is_primary')->default(false);
            $table->unsignedBigInteger('primary_guard')->storedAs('IF(is_primary, reel_id, NULL)')->nullable();

            $table->primary(['reel_id', 'product_id']);
            $table->unique(['primary_guard'], 'uq_reel_one_primary');
            $table->foreign('reel_id')->references('id')->on('reels');
            $table->foreign('product_id')->references('id')->on('products');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reel_products');
    }
};
