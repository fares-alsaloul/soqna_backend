<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D-170: a receiving wallet's logo and the wallet app to open from the checkout.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_receiving_wallets', function (Blueprint $table) {
            $table->string('logo_path', 255)->nullable()->after('holder_name');
            $table->string('android_package', 150)->nullable()->after('logo_path');
            $table->string('ios_url', 255)->nullable()->after('android_package');
        });
    }

    public function down(): void
    {
        Schema::table('payment_receiving_wallets', function (Blueprint $table) {
            $table->dropColumn(['logo_path', 'android_package', 'ios_url']);
        });
    }
};
