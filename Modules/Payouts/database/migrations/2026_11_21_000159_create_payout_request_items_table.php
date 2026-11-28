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
        Schema::create('payout_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payout_request_id');
            $table->unsignedBigInteger('commission_id');
            $table->decimal('amount', 18, 2);
            $table->string('status', 10)->default('reserved');
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->unique(['payout_request_id', 'commission_id'], 'uq_payout_item');
            $table->index(['commission_id', 'status'], 'idx_payout_items_commission');
            $table->foreign('payout_request_id')->references('id')->on('payout_requests');
            $table->foreign('commission_id')->references('id')->on('commissions');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `payout_request_items` ADD CONSTRAINT `payout_request_items_chk_1` CHECK (amount > 0)');
        DB::statement("ALTER TABLE `payout_request_items` ADD CONSTRAINT `payout_request_items_chk_2` CHECK (status IN ('reserved','released','paid'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_request_items');
    }
};
