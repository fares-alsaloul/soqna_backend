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
        Schema::create('order_address_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->primary();
            $table->string('recipient_name', 150);
            $table->string('phone', 20);
            $table->string('city', 100);
            $table->string('area', 100);
            $table->string('address_line', 255);
            $table->string('landmark', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->dateTime('created_at');
            $table->foreign('order_id')->references('id')->on('orders');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_address_snapshots');
    }
};
