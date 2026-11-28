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
        Schema::create('payment_transfer_attempts', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('wallet_id');
            $table->string('wallet_type_snapshot', 64);
            $table->string('wallet_number_snapshot', 64);
            $table->string('holder_name_snapshot', 150);
            $table->string('reference_number', 100);
            $table->unsignedBigInteger('proof_file_id');
            $table->char('currency', 3);
            $table->decimal('expected_amount', 18, 2);
            $table->decimal('claimed_amount', 18, 2)->nullable();
            $table->string('status', 24)->default('pending_verification');
            $table->unsignedBigInteger('submitted_by');
            $table->dateTime('submitted_at');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->unsignedBigInteger('pending_guard')->storedAs('IF(status = \'pending_verification\', payment_id, NULL)')->nullable();
            $table->unsignedBigInteger('verified_guard')->storedAs('IF(status = \'verified\', payment_id, NULL)')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->unique(['pending_guard'], 'uq_attempt_one_pending');
            $table->unique(['verified_guard'], 'uq_attempt_one_verified');
            $table->index(['status', 'submitted_at'], 'idx_attempts_queue');
            $table->index(['wallet_id', 'reference_number'], 'idx_attempts_reference');
            $table->foreign('payment_id')->references('id')->on('payments');
            $table->foreign('wallet_id')->references('id')->on('payment_receiving_wallets');
            $table->foreign('proof_file_id')->references('id')->on('private_files');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('submitted_by')->references('id')->on('users');
            $table->foreign('reviewed_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `payment_transfer_attempts` ADD CONSTRAINT `payment_transfer_attempts_chk_1` CHECK (status IN ('pending_verification','verified','rejected'))");
        DB::statement('ALTER TABLE `payment_transfer_attempts` ADD CONSTRAINT `payment_transfer_attempts_chk_2` CHECK (expected_amount > 0)');
        DB::statement('ALTER TABLE `payment_transfer_attempts` ADD CONSTRAINT `payment_transfer_attempts_chk_3` CHECK (claimed_amount IS NULL OR claimed_amount > 0)');
        DB::statement("ALTER TABLE `payment_transfer_attempts` ADD CONSTRAINT `payment_transfer_attempts_chk_4` CHECK (status = 'pending_verification' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL))");
        DB::statement("ALTER TABLE `payment_transfer_attempts` ADD CONSTRAINT `payment_transfer_attempts_chk_5` CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND CHAR_LENGTH(TRIM(rejection_reason)) > 0))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transfer_attempts');
    }
};
