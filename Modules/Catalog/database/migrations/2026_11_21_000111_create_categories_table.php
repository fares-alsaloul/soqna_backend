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
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('slug', 150)->unique();
            $table->string('image_path', 500)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->foreign('parent_id')->references('id')->on('categories');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
