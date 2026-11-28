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
        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id')->nullable();
            $table->string('dispute_type', 20);
            $table->string('status', 10)->default('open');
            $table->string('notes', 2000)->nullable();
            $table->unsignedBigInteger('opened_by');
            $table->dateTime('opened_at');
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('resolution', 1000)->nullable();
            $table->index(['status', 'opened_at'], 'idx_disputes_open');
            $table->foreign('order_id')->references('id')->on('orders');
            $table->foreign('order_item_id')->references('id')->on('order_items');
            $table->foreign('opened_by')->references('id')->on('users');
            $table->foreign('closed_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `disputes` ADD CONSTRAINT `disputes_chk_1` CHECK (status IN ('open','closed'))");
        DB::statement("ALTER TABLE `disputes` ADD CONSTRAINT `disputes_chk_2` CHECK (dispute_type IN ('return','complaint','refund_request','financial'))");
        DB::statement("ALTER TABLE `disputes` ADD CONSTRAINT `disputes_chk_3` CHECK (status = 'open' OR (closed_by IS NOT NULL AND closed_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('disputes');
    }
};
