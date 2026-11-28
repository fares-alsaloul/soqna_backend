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
        Schema::create('referral_clicks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('referral_link_id');
            $table->unsignedBigInteger('visitor_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event_type', 20);
            $table->string('landing_type', 10)->default('product');
            $table->unsignedBigInteger('reel_id')->nullable();
            $table->string('source_platform', 50)->nullable();
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->string('referrer_url', 500)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->char('user_agent_hash', 64)->nullable();
            $table->boolean('is_bot')->default(false);
            $table->boolean('is_duplicate')->default(false);
            $table->boolean('is_qualified')->default(false);
            $table->dateTime('created_at');
            $table->index(['referral_link_id', 'created_at'], 'idx_clicks_link_date');
            $table->index(['visitor_id', 'created_at'], 'idx_clicks_visitor');
            $table->foreign('referral_link_id')->references('id')->on('referral_links');
            $table->foreign('visitor_id')->references('id')->on('referral_visitors');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('reel_id')->references('id')->on('reels');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `referral_clicks` ADD CONSTRAINT `referral_clicks_chk_1` CHECK (event_type IN ('link_click','manual_code','install_referrer'))");
        DB::statement("ALTER TABLE `referral_clicks` ADD CONSTRAINT `referral_clicks_chk_2` CHECK (landing_type IN ('product','reel'))");
        DB::statement("ALTER TABLE `referral_clicks` ADD CONSTRAINT `referral_clicks_chk_3` CHECK (landing_type = 'product' OR reel_id IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_clicks');
    }
};
