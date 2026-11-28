<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// P09 change request on P02 (approved by the owner on 2026-11-22):
// barcode (optional, unique), is_marketable flag (used by P12), and the archived status.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('barcode', 64)->nullable()->unique()->after('sku');
            $table->boolean('is_marketable')->default(false)->after('status');
        });

        DB::statement('ALTER TABLE `products` DROP CHECK `products_chk_1`');
        DB::statement("ALTER TABLE `products` ADD CONSTRAINT `products_chk_1` CHECK (status IN ('draft','active','inactive','archived'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE `products` SET `status` = 'inactive' WHERE `status` = 'archived'");
        DB::statement('ALTER TABLE `products` DROP CHECK `products_chk_1`');
        DB::statement("ALTER TABLE `products` ADD CONSTRAINT `products_chk_1` CHECK (status IN ('draft','active','inactive'))");

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['barcode']);
            $table->dropColumn(['barcode', 'is_marketable']);
        });
    }
};
