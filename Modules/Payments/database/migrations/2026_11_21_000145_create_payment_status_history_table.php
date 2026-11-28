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
        Schema::create('payment_status_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('attempt_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('created_at');
            $table->index(['payment_id', 'created_at'], 'idx_payment_history');
            $table->foreign('payment_id')->references('id')->on('payments');
            $table->foreign('actor_id')->references('id')->on('users');
            $table->foreign('attempt_id')->references('id')->on('payment_transfer_attempts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_status_history');
    }
};
