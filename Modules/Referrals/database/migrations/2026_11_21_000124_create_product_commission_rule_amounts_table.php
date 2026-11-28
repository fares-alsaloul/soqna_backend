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
        Schema::create('product_commission_rule_amounts', function (Blueprint $table) {
            $table->unsignedBigInteger('rule_id');
            $table->char('currency', 3);
            $table->decimal('amount', 18, 2);
            $table->dateTime('created_at');

            $table->primary(['rule_id', 'currency']);
            $table->foreign('rule_id')->references('id')->on('product_commission_rules');
            $table->foreign('currency')->references('code')->on('currencies');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `product_commission_rule_amounts` ADD CONSTRAINT `product_commission_rule_amounts_chk_1` CHECK (amount > 0)');
        DB::statement("ALTER TABLE `product_commission_rule_amounts` ADD CONSTRAINT `product_commission_rule_amounts_chk_2` CHECK (currency <> 'YER')");
    }

    public function down(): void
    {
        Schema::dropIfExists('product_commission_rule_amounts');
    }
};
