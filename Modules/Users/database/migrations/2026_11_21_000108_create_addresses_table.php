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
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('label', 50)->nullable();
            $table->string('recipient_name', 150);
            $table->string('phone', 20);
            $table->unsignedBigInteger('delivery_zone_id');
            $table->string('address_line', 255);
            $table->string('landmark', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('default_guard')->storedAs('IF(is_default AND is_active, user_id, NULL)')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->unique(['default_guard'], 'uq_address_one_default');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('delivery_zone_id')->references('id')->on('delivery_zones');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addresses');
    }
};
