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
        Schema::create('currency_conversion_fee_rules', function (Blueprint $table) {
            $table->id();
            $table->char('from_currency', 3);
            $table->char('to_currency', 3);
            $table->string('fee_type', 16);
            $table->decimal('fee_value', 18, 4);
            $table->dateTime('starts_at');
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at');
            $table->unique(['from_currency', 'to_currency', 'starts_at'], 'uq_conversion_fee_rule');
            $table->foreign('from_currency')->references('code')->on('currencies');
            $table->foreign('to_currency')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `currency_conversion_fee_rules` ADD CONSTRAINT `currency_conversion_fee_rules_chk_1` CHECK (from_currency <> to_currency)');
        DB::statement("ALTER TABLE `currency_conversion_fee_rules` ADD CONSTRAINT `currency_conversion_fee_rules_chk_2` CHECK (fee_type IN ('fixed','percentage'))");
        DB::statement('ALTER TABLE `currency_conversion_fee_rules` ADD CONSTRAINT `currency_conversion_fee_rules_chk_3` CHECK (fee_value >= 0)');
        DB::statement("ALTER TABLE `currency_conversion_fee_rules` ADD CONSTRAINT `currency_conversion_fee_rules_chk_4` CHECK (fee_type <> 'percentage' OR fee_value <= 100)");
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_conversion_fee_rules');
    }
};
