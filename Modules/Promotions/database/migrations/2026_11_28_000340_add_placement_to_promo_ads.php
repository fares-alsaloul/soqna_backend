<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D-168: an ad is a popup (as before) or a slide of the home page banner slider. Existing ads stay popups. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promo_ads', function (Blueprint $table) {
            $table->string('placement', 10)->default('popup')->after('name');
            $table->index(['placement', 'is_active'], 'promo_ads_placement_index');
        });
    }

    public function down(): void
    {
        Schema::table('promo_ads', function (Blueprint $table) {
            $table->dropIndex('promo_ads_placement_index');
            $table->dropColumn('placement');
        });
    }
};
