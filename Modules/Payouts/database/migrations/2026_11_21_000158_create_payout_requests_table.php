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
        Schema::create('payout_requests', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('reseller_profile_id');
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('payout_account_id');
            $table->string('request_type', 10);
            $table->string('status', 16)->default('processing');
            $table->char('wallet_currency', 3);
            $table->decimal('gross_amount', 18, 2);
            $table->char('payout_currency', 3);
            $table->unsignedBigInteger('exchange_rate_id')->nullable();
            $table->decimal('exchange_rate', 18, 8)->nullable();
            $table->decimal('converted_amount', 18, 2);
            $table->decimal('conversion_fee', 18, 2)->default(0);
            $table->decimal('payout_fee', 18, 2)->default(0);
            $table->decimal('net_amount', 18, 2);
            $table->string('idempotency_key', 100)->unique();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['status', 'created_at'], 'idx_payouts_status');
            $table->index(['reseller_profile_id', 'created_at'], 'idx_payouts_reseller');
            $table->foreign('reseller_profile_id')->references('id')->on('reseller_profiles');
            $table->foreign('wallet_id')->references('id')->on('reseller_wallets');
            $table->foreign('payout_account_id')->references('id')->on('reseller_payout_accounts');
            $table->foreign('wallet_currency')->references('code')->on('currencies');
            $table->foreign('payout_currency')->references('code')->on('currencies');
            $table->foreign('exchange_rate_id')->references('id')->on('exchange_rates');
            $table->foreign('reviewed_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_1` CHECK (request_type IN ('full','partial'))");
        DB::statement("ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_2` CHECK (status IN ('processing','approved','rejected','paid','failed'))");
        DB::statement('ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_3` CHECK (gross_amount > 0 AND converted_amount > 0)');
        DB::statement('ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_4` CHECK (conversion_fee >= 0 AND payout_fee >= 0)');
        DB::statement('ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_5` CHECK (net_amount >= 0)');
        DB::statement('ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_6` CHECK (wallet_currency = payout_currency OR (exchange_rate_id IS NOT NULL AND exchange_rate IS NOT NULL))');
        DB::statement("ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_7` CHECK (status <> 'rejected' OR rejection_reason IS NOT NULL)");
        DB::statement("ALTER TABLE `payout_requests` ADD CONSTRAINT `payout_requests_chk_8` CHECK (status <> 'failed' OR failure_reason IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_requests');
    }
};
