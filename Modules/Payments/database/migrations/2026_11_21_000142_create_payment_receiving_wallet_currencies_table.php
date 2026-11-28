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
        Schema::create('payment_receiving_wallet_currencies', function (Blueprint $table) {
            $table->unsignedBigInteger('wallet_id');
            $table->char('currency', 3);

            $table->primary(['wallet_id', 'currency']);
            $table->foreign('wallet_id')->references('id')->on('payment_receiving_wallets');
            $table->foreign('currency')->references('code')->on('currencies');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_receiving_wallet_currencies');
    }
};
