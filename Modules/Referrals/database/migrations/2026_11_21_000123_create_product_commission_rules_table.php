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
        Schema::create('product_commission_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('version');
            $table->string('commission_type', 16);
            $table->decimal('base_amount_yer', 18, 2)->nullable();
            $table->decimal('rate_percent', 5, 2)->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->dateTime('superseded_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at');
            $table->unique(['product_id', 'version'], 'uq_rule_version');
            $table->index(['product_id', 'is_active', 'superseded_at'], 'idx_rule_active');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `product_commission_rules` ADD CONSTRAINT `product_commission_rules_chk_1` CHECK (commission_type IN ('fixed','percentage'))");
        DB::statement("ALTER TABLE `product_commission_rules` ADD CONSTRAINT `product_commission_rules_chk_2` CHECK ((commission_type = 'fixed' AND base_amount_yer IS NOT NULL AND rate_percent IS NULL) OR (commission_type = 'percentage' AND rate_percent IS NOT NULL AND base_amount_yer IS NULL))");
        DB::statement('ALTER TABLE `product_commission_rules` ADD CONSTRAINT `product_commission_rules_chk_3` CHECK (base_amount_yer IS NULL OR base_amount_yer > 0)');
        DB::statement('ALTER TABLE `product_commission_rules` ADD CONSTRAINT `product_commission_rules_chk_4` CHECK (rate_percent IS NULL OR (rate_percent > 0 AND rate_percent <= 100))');
        DB::statement('ALTER TABLE `product_commission_rules` ADD CONSTRAINT `product_commission_rules_chk_5` CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at > starts_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_commission_rules');
    }
};
