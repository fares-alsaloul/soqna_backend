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
        Schema::create('reseller_payout_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reseller_profile_id');
            $table->string('method_type', 20);
            $table->string('method_name', 100);
            $table->text('account_details_encrypted');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->dateTime('otp_verified_at');
            $table->unsignedBigInteger('default_guard')->storedAs('IF(is_default AND is_active, reseller_profile_id, NULL)')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->unique(['default_guard'], 'uq_payout_account_one_default');
            $table->foreign('reseller_profile_id')->references('id')->on('reseller_profiles');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `reseller_payout_accounts` ADD CONSTRAINT `reseller_payout_accounts_chk_1` CHECK (method_type IN ('bank','e_wallet','local_method'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_payout_accounts');
    }
};
