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
        Schema::create('special_request_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('special_request_id');
            $table->unsignedBigInteger('file_id');
            $table->dateTime('created_at');
            $table->foreign('special_request_id')->references('id')->on('special_requests');
            $table->foreign('file_id')->references('id')->on('private_files');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_request_images');
    }
};
