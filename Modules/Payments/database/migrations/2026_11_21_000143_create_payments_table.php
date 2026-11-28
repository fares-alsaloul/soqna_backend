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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('method', 20);
            $table->string('status', 24)->default('pending');
            $table->char('currency', 3);
            $table->decimal('amount', 18, 2);
            $table->decimal('collected_amount', 18, 2)->nullable();
            $table->unsignedBigInteger('collected_by')->nullable();
            $table->dateTime('collected_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['status', 'created_at'], 'idx_payments_status');
            $table->foreign('order_id')->references('id')->on('orders');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('collected_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `payments` ADD CONSTRAINT `payments_chk_1` CHECK (method IN ('cod','wallet_transfer'))");
        DB::statement("ALTER TABLE `payments` ADD CONSTRAINT `payments_chk_2` CHECK (status IN ('pending','pending_verification','paid','voided','failed','expired', 'partially_refunded','refunded'))");
        DB::statement('ALTER TABLE `payments` ADD CONSTRAINT `payments_chk_3` CHECK (amount > 0)');
        DB::statement("ALTER TABLE `payments` ADD CONSTRAINT `payments_chk_4` CHECK (status <> 'pending_verification' OR method = 'wallet_transfer')");
        DB::statement("ALTER TABLE `payments` ADD CONSTRAINT `payments_chk_5` CHECK (status NOT IN ('paid','partially_refunded','refunded') OR paid_at IS NOT NULL)");
        DB::statement("ALTER TABLE `payments` ADD CONSTRAINT `payments_chk_6` CHECK (method <> 'cod' OR status <> 'paid' OR (collected_amount IS NOT NULL AND collected_by IS NOT NULL AND collected_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
