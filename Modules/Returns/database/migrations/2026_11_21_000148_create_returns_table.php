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
        Schema::create('returns', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('order_id');
            $table->string('status', 16)->default('requested');
            $table->string('reason_type', 20);
            $table->string('cost_bearer', 10);
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['order_id'], 'idx_returns_order');
            $table->foreign('order_id')->references('id')->on('orders');
            $table->foreign('created_by')->references('id')->on('users');
            $table->foreign('decided_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `returns` ADD CONSTRAINT `returns_chk_1` CHECK (status IN ('requested','approved','rejected','received','refunded'))");
        DB::statement("ALTER TABLE `returns` ADD CONSTRAINT `returns_chk_2` CHECK (reason_type IN ('defect','wrong_item','change_of_mind','other'))");
        DB::statement("ALTER TABLE `returns` ADD CONSTRAINT `returns_chk_3` CHECK (cost_bearer IN ('store','customer'))");
        DB::statement("ALTER TABLE `returns` ADD CONSTRAINT `returns_chk_4` CHECK (status <> 'rejected' OR rejection_reason IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('returns');
    }
};
