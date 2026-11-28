<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Generated from docs/database/reference-schema.sql (P02, approved). Do not edit by hand:
// schema changes go through a change request and a new migration.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_code_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('visitor_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('entered_code', 32);
            $table->boolean('is_successful');
            $table->char('ip_hash', 64)->nullable();
            $table->dateTime('created_at');
            $table->index(['visitor_id', 'created_at'], 'idx_code_attempts_visitor');
            $table->index(['ip_hash', 'created_at'], 'idx_code_attempts_ip');
            $table->foreign('visitor_id')->references('id')->on('referral_visitors');
            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_code_attempts');
    }
};
