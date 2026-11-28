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
        Schema::create('special_request_offers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('special_request_id');
            $table->decimal('price', 18, 2);
            $table->char('currency', 3);
            $table->unsignedSmallInteger('availability_days');
            $table->dateTime('response_deadline_at');
            $table->string('status', 10)->default('sent');
            $table->unsignedBigInteger('created_by');
            $table->dateTime('responded_at')->nullable();
            $table->dateTime('created_at');
            $table->foreign('special_request_id')->references('id')->on('special_requests');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `special_request_offers` ADD CONSTRAINT `special_request_offers_chk_1` CHECK (price > 0)');
        DB::statement("ALTER TABLE `special_request_offers` ADD CONSTRAINT `special_request_offers_chk_2` CHECK (status IN ('sent','accepted','declined','expired'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('special_request_offers');
    }
};
