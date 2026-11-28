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
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('from_currency', 3);
            $table->char('to_currency', 3);
            $table->decimal('rate', 18, 8);
            $table->string('source', 100);
            $table->dateTime('valid_from');
            $table->dateTime('expires_at');
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at');
            $table->unique(['from_currency', 'to_currency', 'valid_from'], 'uq_exchange_rate_start');
            $table->index(['expires_at'], 'idx_exchange_rate_expiry');
            $table->foreign('from_currency')->references('code')->on('currencies');
            $table->foreign('to_currency')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `exchange_rates` ADD CONSTRAINT `exchange_rates_chk_1` CHECK (from_currency <> to_currency)');
        DB::statement('ALTER TABLE `exchange_rates` ADD CONSTRAINT `exchange_rates_chk_2` CHECK (rate > 0)');
        DB::statement('ALTER TABLE `exchange_rates` ADD CONSTRAINT `exchange_rates_chk_3` CHECK (expires_at > valid_from)');
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
