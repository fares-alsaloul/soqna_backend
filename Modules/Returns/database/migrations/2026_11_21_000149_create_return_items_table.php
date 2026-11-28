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
        Schema::create('return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('return_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedInteger('quantity');
            $table->string('condition_note', 500)->nullable();
            $table->unique(['return_id', 'order_item_id'], 'uq_return_item');
            $table->foreign('return_id')->references('id')->on('returns');
            $table->foreign('order_item_id')->references('id')->on('order_items');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `return_items` ADD CONSTRAINT `return_items_chk_1` CHECK (quantity > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('return_items');
    }
};
