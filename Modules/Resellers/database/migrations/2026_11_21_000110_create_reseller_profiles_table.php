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
        Schema::create('reseller_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('application_id');
            $table->string('status', 16)->default('active');
            $table->dateTime('approved_at');
            $table->dateTime('suspended_at')->nullable();
            $table->unsignedBigInteger('suspended_by')->nullable();
            $table->string('suspension_reason', 500)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('application_id')->references('id')->on('reseller_applications');
            $table->foreign('suspended_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `reseller_profiles` ADD CONSTRAINT `reseller_profiles_chk_1` CHECK (status IN ('active','suspended'))");
        DB::statement("ALTER TABLE `reseller_profiles` ADD CONSTRAINT `reseller_profiles_chk_2` CHECK (status <> 'suspended' OR suspension_reason IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_profiles');
    }
};
