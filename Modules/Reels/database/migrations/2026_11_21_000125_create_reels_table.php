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
        Schema::create('reels', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('video_path', 500);
            $table->string('thumbnail_path', 500)->nullable();
            $table->unsignedSmallInteger('duration_seconds');
            $table->unsignedBigInteger('size_bytes');
            $table->string('status', 16)->default('draft');
            $table->integer('sort_order')->default(0);
            $table->unsignedBigInteger('uploaded_by');
            $table->dateTime('published_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['status', 'sort_order'], 'idx_reels_status_order');
            $table->foreign('uploaded_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `reels` ADD CONSTRAINT `reels_chk_1` CHECK (status IN ('draft','published','hidden','archived'))");
        DB::statement('ALTER TABLE `reels` ADD CONSTRAINT `reels_chk_2` CHECK (duration_seconds > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('reels');
    }
};
