<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-166 guest checkout (owner approval, 2026-11-28):
 * - users.is_guest: a buyer who ordered without creating an account (phone verified by OTP, no usable password).
 *   Registering later with the same phone turns the row into a normal account, with its orders.
 * - carts: a guest cart is keyed by the SHA-256 of a random token kept by the device (user_id null).
 * - otp_codes: new purpose guest_checkout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_guest')->default(false)->after('status');
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->char('guest_token_hash', 64)->nullable()->unique('uq_carts_guest_token')->after('user_id');
        });
        DB::statement('ALTER TABLE `carts` ADD CONSTRAINT `carts_chk_owner` CHECK ((user_id IS NULL) <> (guest_token_hash IS NULL))');

        DB::statement('ALTER TABLE `otp_codes` DROP CHECK `otp_codes_chk_1`');
        DB::statement("ALTER TABLE `otp_codes` ADD CONSTRAINT `otp_codes_chk_1` CHECK (purpose IN ('register','password_reset','payout_account_change','guest_checkout'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE `otp_codes` DROP CHECK `otp_codes_chk_1`');
        DB::statement("ALTER TABLE `otp_codes` ADD CONSTRAINT `otp_codes_chk_1` CHECK (purpose IN ('register','password_reset','payout_account_change'))");

        DB::statement('ALTER TABLE `carts` DROP CHECK `carts_chk_owner`');
        DB::table('carts')->whereNull('user_id')->delete();
        Schema::table('carts', function (Blueprint $table) {
            $table->dropUnique('uq_carts_guest_token');
            $table->dropColumn('guest_token_hash');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_guest');
        });
    }
};
