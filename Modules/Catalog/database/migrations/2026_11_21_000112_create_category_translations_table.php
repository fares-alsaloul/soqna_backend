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
        Schema::create('category_translations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('category_id');
            $table->string('locale', 8);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->unique(['category_id', 'locale'], 'uq_category_locale');
            $table->foreign('category_id')->references('id')->on('categories');
            $table->foreign('locale')->references('code')->on('languages');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_translations');
    }
};
