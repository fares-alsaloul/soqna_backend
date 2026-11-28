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
        Schema::create('review_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('review_id');
            $table->unsignedBigInteger('reported_by');
            $table->string('reason', 500);
            $table->string('status', 12)->default('open');
            $table->unsignedBigInteger('handled_by')->nullable();
            $table->dateTime('handled_at')->nullable();
            $table->dateTime('created_at');
            $table->unique(['review_id', 'reported_by'], 'uq_review_report');
            $table->foreign('review_id')->references('id')->on('product_reviews');
            $table->foreign('reported_by')->references('id')->on('users');
            $table->foreign('handled_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `review_reports` ADD CONSTRAINT `review_reports_chk_1` CHECK (status IN ('open','dismissed','actioned'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('review_reports');
    }
};
