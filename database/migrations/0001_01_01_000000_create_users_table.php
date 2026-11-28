<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Laravel's users table, modified to the approved P02 schema (docs/database/reference-schema.sql).
        // Phone sign-in (D-62); languages and currencies are created earlier by the Settings and Currency modules.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('name', 150);
            $table->string('phone', 20)->unique();
            $table->dateTime('phone_verified_at')->nullable();
            $table->string('email', 190)->nullable()->unique();
            $table->string('password', 255);
            $table->string('preferred_locale', 8)->default('ar');
            $table->char('preferred_currency', 3)->default('YER');
            $table->string('status', 16)->default('active');
            $table->dateTime('last_login_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->foreign('preferred_locale')->references('code')->on('languages');
            $table->foreign('preferred_currency')->references('code')->on('currencies');
        });

        DB::statement("ALTER TABLE `users` ADD CONSTRAINT `users_chk_1` CHECK (status IN ('active','suspended'))");

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
