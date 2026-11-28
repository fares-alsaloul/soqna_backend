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
        Schema::create('referral_links', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('reseller_profile_id');
            $table->unsignedBigInteger('product_id');
            $table->string('token', 64)->unique();
            $table->string('short_code', 16)->unique();
            $table->string('status', 16)->default('active');
            $table->string('disabled_by_type', 16)->nullable();
            $table->unsignedBigInteger('disabled_by')->nullable();
            $table->dateTime('disabled_at')->nullable();
            $table->unsignedInteger('clicks_count')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->unique(['reseller_profile_id', 'product_id'], 'uq_link_reseller_product');
            $table->foreign('reseller_profile_id')->references('id')->on('reseller_profiles');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('disabled_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `referral_links` ADD CONSTRAINT `referral_links_chk_1` CHECK (status IN ('active','disabled'))");
        DB::statement("ALTER TABLE `referral_links` ADD CONSTRAINT `referral_links_chk_2` CHECK (disabled_by_type IS NULL OR disabled_by_type IN ('reseller','admin'))");
        DB::statement("ALTER TABLE `referral_links` ADD CONSTRAINT `referral_links_chk_3` CHECK (status = 'active' OR (disabled_by_type IS NOT NULL AND disabled_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_links');
    }
};
