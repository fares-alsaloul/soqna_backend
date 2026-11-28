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
        Schema::create('special_requests', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('description', 2000);
            $table->string('status', 16)->default('submitted');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['user_id', 'status'], 'idx_special_requests_user');
            $table->index(['status', 'created_at'], 'idx_special_requests_queue');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('assigned_to')->references('id')->on('users');
            $table->foreign('product_id')->references('id')->on('products');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `special_requests` ADD CONSTRAINT `special_requests_chk_1` CHECK (status IN ('submitted','in_review','offered','accepted','declined','expired', 'unavailable','fulfilled','cancelled'))");
        DB::statement("ALTER TABLE `special_requests` ADD CONSTRAINT `special_requests_chk_2` CHECK (status <> 'fulfilled' OR product_id IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('special_requests');
    }
};
