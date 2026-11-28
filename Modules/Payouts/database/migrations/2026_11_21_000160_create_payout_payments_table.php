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
        Schema::create('payout_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payout_request_id')->unique();
            $table->string('reference_number', 100);
            $table->unsignedBigInteger('proof_file_id')->nullable();
            $table->char('currency', 3);
            $table->decimal('paid_amount', 18, 2);
            $table->unsignedBigInteger('paid_by');
            $table->dateTime('paid_at');
            $table->dateTime('created_at');
            $table->foreign('payout_request_id')->references('id')->on('payout_requests');
            $table->foreign('proof_file_id')->references('id')->on('private_files');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('paid_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `payout_payments` ADD CONSTRAINT `payout_payments_chk_1` CHECK (paid_amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_payments');
    }
};
