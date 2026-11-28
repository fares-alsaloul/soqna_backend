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
        Schema::create('referral_attributions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('visitor_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('referral_link_id');
            $table->unsignedBigInteger('click_id');
            $table->string('status', 16)->default('active');
            $table->dateTime('attributed_at');
            $table->dateTime('expires_at')->nullable();
            $table->unsignedBigInteger('replaced_by_id')->nullable();
            $table->dateTime('user_linked_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['user_id', 'product_id', 'status'], 'idx_attr_user_product');
            $table->index(['visitor_id', 'product_id', 'status'], 'idx_attr_visitor_product');
            $table->foreign('visitor_id')->references('id')->on('referral_visitors');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('referral_link_id')->references('id')->on('referral_links');
            $table->foreign('click_id')->references('id')->on('referral_clicks');
            $table->foreign('replaced_by_id')->references('id')->on('referral_attributions');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `referral_attributions` ADD CONSTRAINT `referral_attributions_chk_1` CHECK (visitor_id IS NOT NULL OR user_id IS NOT NULL)');
        DB::statement("ALTER TABLE `referral_attributions` ADD CONSTRAINT `referral_attributions_chk_2` CHECK (status IN ('active','replaced','expired'))");
        DB::statement('ALTER TABLE `referral_attributions` ADD CONSTRAINT `referral_attributions_chk_3` CHECK (expires_at IS NULL OR expires_at > attributed_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_attributions');
    }
};
