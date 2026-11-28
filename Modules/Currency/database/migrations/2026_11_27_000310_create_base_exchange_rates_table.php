<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Base exchange rates (D-163, approved 2026-11-27): YER is the reference currency. Staff enter, per currency,
 * how many YER one unit is worth; every pair in exchange_rates is computed from these. Append-only, like
 * exchange_rates: a rate is never edited, a newer one takes over from its start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('base_exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('currency', 3);
            $table->decimal('yer_per_unit', 24, 12);
            $table->string('source', 100);
            $table->dateTime('valid_from');
            $table->dateTime('expires_at');
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at');
            $table->unique(['currency', 'valid_from'], 'uq_base_exchange_rate_start');
            $table->index(['expires_at'], 'idx_base_exchange_rate_expiry');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE `base_exchange_rates` ADD CONSTRAINT `base_exchange_rates_chk_1` CHECK (currency <> 'YER')");
        DB::statement('ALTER TABLE `base_exchange_rates` ADD CONSTRAINT `base_exchange_rates_chk_2` CHECK (yer_per_unit > 0)');
        DB::statement('ALTER TABLE `base_exchange_rates` ADD CONSTRAINT `base_exchange_rates_chk_3` CHECK (expires_at > valid_from)');

        // Where each pair comes from. Existing rows were entered by hand: they stay as history, marked "manual".
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->string('origin', 10)->default('manual')->after('source');
            $table->unsignedBigInteger('base_exchange_rate_id')->nullable()->after('origin');
            $table->unsignedBigInteger('cross_base_exchange_rate_id')->nullable()->after('base_exchange_rate_id');
            $table->foreign('base_exchange_rate_id')->references('id')->on('base_exchange_rates');
            $table->foreign('cross_base_exchange_rate_id')->references('id')->on('base_exchange_rates');
        });
        DB::statement("ALTER TABLE `exchange_rates` ADD CONSTRAINT `exchange_rates_chk_4` CHECK (origin IN ('manual','derived'))");

        // 12 decimal places, so inverse rates such as 1/1600 keep their precision (owner's choice, D-163).
        // Widening only: every stored value is kept exactly.
        DB::statement('ALTER TABLE `exchange_rates` MODIFY `rate` DECIMAL(24,12) NOT NULL');
        DB::statement('ALTER TABLE `order_items` MODIFY `commission_exchange_rate` DECIMAL(24,12) NULL');
        DB::statement('ALTER TABLE `payout_requests` MODIFY `exchange_rate` DECIMAL(24,12) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE `payout_requests` MODIFY `exchange_rate` DECIMAL(18,8) NULL');
        DB::statement('ALTER TABLE `order_items` MODIFY `commission_exchange_rate` DECIMAL(18,8) NULL');
        DB::statement('ALTER TABLE `exchange_rates` MODIFY `rate` DECIMAL(18,8) NOT NULL');

        DB::statement('ALTER TABLE `exchange_rates` DROP CHECK `exchange_rates_chk_4`');
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->dropForeign(['base_exchange_rate_id']);
            $table->dropForeign(['cross_base_exchange_rate_id']);
            $table->dropColumn(['origin', 'base_exchange_rate_id', 'cross_base_exchange_rate_id']);
        });

        Schema::dropIfExists('base_exchange_rates');
    }
};
