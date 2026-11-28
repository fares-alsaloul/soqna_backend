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
        Schema::create('commission_status_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('commission_id');
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->dateTime('created_at');
            $table->index(['commission_id', 'created_at'], 'idx_commission_history');
            $table->foreign('commission_id')->references('id')->on('commissions');
            $table->foreign('actor_id')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_status_history');
    }
};
