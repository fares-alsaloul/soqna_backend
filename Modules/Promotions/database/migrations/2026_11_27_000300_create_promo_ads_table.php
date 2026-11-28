<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Promotional pop-up ads shown when the app or the web store opens (D-162). No discount data: prices stay unified. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promo_ads', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('name', 150); // internal name for staff, never shown to shoppers
            // Arabic image (required) and an optional English image; each stored in two sizes (WebP).
            $table->string('image_path');
            $table->string('image_small_path');
            $table->unsignedSmallInteger('image_width');
            $table->unsignedSmallInteger('image_height');
            $table->string('image_en_path')->nullable();
            $table->string('image_en_small_path')->nullable();
            $table->unsignedSmallInteger('image_en_width')->nullable();
            $table->unsignedSmallInteger('image_en_height')->nullable();
            $table->string('link_type', 20)->default('none');
            $table->string('link_value', 500)->nullable();
            $table->string('audience', 12)->default('all');
            $table->string('frequency', 16)->default('once');
            $table->unsignedTinyInteger('frequency_days')->nullable();
            $table->unsignedTinyInteger('auto_close_seconds')->default(0);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('priority')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'starts_at', 'ends_at'], 'promo_ads_live_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promo_ads');
    }
};
