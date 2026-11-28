<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// P13 change request on P02 (approved by the owner on 2026-11-23): the Idempotency-Key of POST /checkout,
// stored as SHA-256 of "user id:key", so retrying the same checkout returns the same order and never a second one.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->char('checkout_key', 64)->nullable()->unique()->after('public_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['checkout_key']);
            $table->dropColumn('checkout_key');
        });
    }
};
