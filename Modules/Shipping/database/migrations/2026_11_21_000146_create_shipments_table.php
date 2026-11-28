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
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->string('status', 24)->default('pending');
            $table->string('tracking_number', 100)->nullable();
            $table->dateTime('shipped_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['status'], 'idx_shipments_status');
            $table->foreign('order_id')->references('id')->on('orders');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `shipments` ADD CONSTRAINT `shipments_chk_1` CHECK (status IN ('pending','preparing','out_for_delivery','delivered','refused', 'returned_to_warehouse','cancelled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};
