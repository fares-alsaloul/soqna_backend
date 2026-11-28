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
        Schema::create('reel_likes', function (Blueprint $table) {
            $table->unsignedBigInteger('reel_id');
            $table->unsignedBigInteger('user_id');
            $table->dateTime('created_at');

            $table->primary(['reel_id', 'user_id']);
            $table->foreign('reel_id')->references('id')->on('reels');
            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reel_likes');
    }
};
