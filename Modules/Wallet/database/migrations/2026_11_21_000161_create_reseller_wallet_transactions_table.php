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
        Schema::create('reseller_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('wallet_id');
            $table->string('entry_type', 32);
            $table->string('from_bucket', 16)->nullable();
            $table->string('to_bucket', 16)->nullable();
            $table->decimal('amount', 18, 2);
            $table->char('currency', 3);
            $table->unsignedBigInteger('commission_id')->nullable();
            $table->unsignedBigInteger('payout_request_id')->nullable();
            $table->unsignedBigInteger('reversal_of_id')->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at');
            $table->index(['wallet_id', 'created_at'], 'idx_wallet_tx_wallet');
            $table->index(['commission_id'], 'idx_wallet_tx_commission');
            $table->foreign('wallet_id')->references('id')->on('reseller_wallets');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('commission_id')->references('id')->on('commissions');
            $table->foreign('payout_request_id')->references('id')->on('payout_requests');
            $table->foreign('reversal_of_id')->references('id')->on('reseller_wallet_transactions');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `reseller_wallet_transactions` ADD CONSTRAINT `reseller_wallet_transactions_chk_1` CHECK (amount > 0)');
        DB::statement("ALTER TABLE `reseller_wallet_transactions` ADD CONSTRAINT `reseller_wallet_transactions_chk_2` CHECK (from_bucket IS NULL OR from_bucket IN ('pending','approved','available','reserved'))");
        DB::statement("ALTER TABLE `reseller_wallet_transactions` ADD CONSTRAINT `reseller_wallet_transactions_chk_3` CHECK (to_bucket IS NULL OR to_bucket IN ('pending','approved','available','reserved'))");
        DB::statement('ALTER TABLE `reseller_wallet_transactions` ADD CONSTRAINT `reseller_wallet_transactions_chk_4` CHECK (from_bucket IS NOT NULL OR to_bucket IS NOT NULL)');
        DB::statement('ALTER TABLE `reseller_wallet_transactions` ADD CONSTRAINT `reseller_wallet_transactions_chk_5` CHECK (from_bucket IS NULL OR to_bucket IS NULL OR from_bucket <> to_bucket)');
        DB::statement("ALTER TABLE `reseller_wallet_transactions` ADD CONSTRAINT `reseller_wallet_transactions_chk_6` CHECK (entry_type IN ('commission_created','commission_approved','commission_made_available', 'commission_cancelled','commission_reversed','clawback', 'payout_reserved','payout_released','payout_paid','adjustment'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_wallet_transactions');
    }
};
