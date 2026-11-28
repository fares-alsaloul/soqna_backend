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
        Schema::create('payout_fee_rules', function (Blueprint $table) {
            $table->id();
            $table->string('method_type', 20);
            $table->char('currency', 3);
            $table->string('fee_type', 16);
            $table->decimal('fee_value', 18, 4);
            $table->decimal('min_amount', 18, 2)->nullable();
            $table->dateTime('starts_at');
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at');
            $table->unique(['method_type', 'currency', 'starts_at'], 'uq_payout_fee_rule');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `payout_fee_rules` ADD CONSTRAINT `payout_fee_rules_chk_1` CHECK (method_type IN ('bank','e_wallet','local_method'))");
        DB::statement("ALTER TABLE `payout_fee_rules` ADD CONSTRAINT `payout_fee_rules_chk_2` CHECK (fee_type IN ('fixed','percentage'))");
        DB::statement('ALTER TABLE `payout_fee_rules` ADD CONSTRAINT `payout_fee_rules_chk_3` CHECK (fee_value >= 0)');
        DB::statement("ALTER TABLE `payout_fee_rules` ADD CONSTRAINT `payout_fee_rules_chk_4` CHECK (fee_type <> 'percentage' OR fee_value <= 100)");
        DB::statement('ALTER TABLE `payout_fee_rules` ADD CONSTRAINT `payout_fee_rules_chk_5` CHECK (min_amount IS NULL OR min_amount >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_fee_rules');
    }
};
