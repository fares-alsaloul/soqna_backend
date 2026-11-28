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
        Schema::create('special_request_status_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('special_request_id');
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->dateTime('created_at');
            $table->index(['special_request_id', 'created_at'], 'idx_special_request_history');
            $table->foreign('special_request_id')->references('id')->on('special_requests');
            $table->foreign('actor_id')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_request_status_history');
    }
};
