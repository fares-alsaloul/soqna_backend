<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Generated from docs/database/reference-schema.sql (P02, approved). Do not edit by hand:
// schema changes go through a change request and a new migration.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_translations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('locale', 8);
            $table->string('name', 255);
            $table->string('short_description', 500)->nullable();
            $table->text('description')->nullable();
            $table->unique(['product_id', 'locale'], 'uq_product_locale');
            $table->fullText(['name', 'short_description'], 'ft_product_name');
            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('locale')->references('code')->on('languages');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_translations');
    }
};
