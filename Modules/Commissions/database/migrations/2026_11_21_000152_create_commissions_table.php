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
        Schema::create('commissions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('order_item_id')->unique();
            $table->unsignedBigInteger('reseller_profile_id');
            $table->unsignedBigInteger('referral_link_id');
            $table->unsignedBigInteger('referral_attribution_id');
            $table->char('currency', 3);
            $table->unsignedInteger('quantity');
            $table->decimal('unit_amount', 18, 2);
            $table->decimal('gross_amount', 18, 2);
            $table->unsignedInteger('returned_quantity')->default(0);
            $table->decimal('reversed_amount', 18, 2)->default(0);
            $table->decimal('net_amount', 18, 2);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->string('status', 16)->default('pending');
            $table->boolean('review_hold')->default(false);
            $table->string('review_hold_reason', 500)->nullable();
            $table->dateTime('pending_at');
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('available_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('reversed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['reseller_profile_id', 'status', 'currency'], 'idx_commissions_reseller');
            $table->index(['referral_link_id', 'currency', 'status'], 'idx_commissions_link');
            $table->foreign('order_item_id')->references('id')->on('order_items');
            $table->foreign('reseller_profile_id')->references('id')->on('reseller_profiles');
            $table->foreign('referral_link_id')->references('id')->on('referral_links');
            $table->foreign('referral_attribution_id')->references('id')->on('referral_attributions');
            $table->foreign('currency')->references('code')->on('currencies');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_1` CHECK (status IN ('pending','approved','available','paid','cancelled','reversed'))");
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_2` CHECK (quantity > 0)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_3` CHECK (returned_quantity <= quantity)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_4` CHECK (unit_amount >= 0)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_5` CHECK (gross_amount = unit_amount * quantity)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_6` CHECK (reversed_amount >= 0 AND reversed_amount <= gross_amount)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_7` CHECK (net_amount = gross_amount - reversed_amount)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_8` CHECK (paid_amount >= 0)');
        DB::statement('ALTER TABLE `commissions` ADD CONSTRAINT `commissions_chk_9` CHECK (review_hold = FALSE OR review_hold_reason IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
    }
};
