<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// P09b change request on P02 (approved by the owner on 2026-11-24, decisions batch 21, D-146):
// share_count is the reel's share counter (D-74, BR-201). Kept on archive, like views and likes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reels', function (Blueprint $table) {
            $table->unsignedInteger('share_count')->default(0)->after('size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('reels', function (Blueprint $table) {
            $table->dropColumn('share_count');
        });
    }
};
