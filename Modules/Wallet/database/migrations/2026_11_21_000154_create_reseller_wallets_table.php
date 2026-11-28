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
        Schema::create('reseller_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reseller_profile_id');
            $table->char('currency', 3);
            $table->decimal('pending_balance', 18, 2)->default(0);
            $table->decimal('approved_balance', 18, 2)->default(0);
            $table->decimal('available_balance', 18, 2)->default(0);
            $table->decimal('reserved_balance', 18, 2)->default(0);
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->unique(['reseller_profile_id', 'currency'], 'uq_reseller_wallet');
            $table->foreign('reseller_profile_id')->references('id')->on('reseller_profiles');
            $table->foreign('currency')->references('code')->on('currencies');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `reseller_wallets` ADD CONSTRAINT `reseller_wallets_chk_1` CHECK (pending_balance >= 0 AND approved_balance >= 0 AND reserved_balance >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_wallets');
    }
};
