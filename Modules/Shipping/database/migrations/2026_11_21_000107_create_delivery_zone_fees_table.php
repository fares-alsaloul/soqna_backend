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
        Schema::create('delivery_zone_fees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_zone_id');
            $table->char('currency', 3);
            $table->decimal('amount', 18, 2);
            $table->dateTime('starts_at');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at');
            $table->unique(['delivery_zone_id', 'currency', 'starts_at'], 'uq_zone_fee');
            $table->foreign('delivery_zone_id')->references('id')->on('delivery_zones');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `delivery_zone_fees` ADD CONSTRAINT `delivery_zone_fees_chk_1` CHECK (amount >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zone_fees');
    }
};
