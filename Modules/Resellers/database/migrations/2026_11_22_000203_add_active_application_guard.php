<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// P11 change request on P02 (approved by the owner on 2026-11-22): at most one open application
// (pending or changes_requested) per user, enforced by the database even for concurrent requests.
// Same technique as product_images.primary_guard.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reseller_applications', function (Blueprint $table) {
            $table->unsignedBigInteger('open_guard')
                ->storedAs("IF(status IN ('pending','changes_requested'), user_id, NULL)")
                ->nullable()
                ->after('status');
            $table->unique(['open_guard'], 'uq_reseller_app_one_open');
        });
    }

    public function down(): void
    {
        Schema::table('reseller_applications', function (Blueprint $table) {
            $table->dropUnique('uq_reseller_app_one_open');
            $table->dropColumn('open_guard');
        });
    }
};
