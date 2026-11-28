<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// P15 change request on P02 (approved by the owner on 2026-11-23, decisions batch 15):
// - delivered_at: when the order was delivered;
// - return_window_ends_at: computed and stored at delivery, so a later change of the setting never moves it (D-108);
// - return_window_closed_at: when ReturnWindowClosed was announced, so it is announced once only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dateTime('delivered_at')->nullable()->after('cancellation_reason');
            $table->dateTime('return_window_ends_at')->nullable()->after('delivered_at');
            $table->dateTime('return_window_closed_at')->nullable()->after('return_window_ends_at');
            $table->index(['return_window_closed_at', 'return_window_ends_at'], 'idx_orders_return_window');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_return_window');
            $table->dropColumn(['delivered_at', 'return_window_ends_at', 'return_window_closed_at']);
        });
    }
};
