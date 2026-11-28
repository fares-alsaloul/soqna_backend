<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Generated from docs/database/reference-schema.sql (P02, approved). Do not edit by hand:
// schema changes go through a change request and a new migration.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('return_id')->nullable();
            $table->char('currency', 3);
            $table->decimal('amount', 18, 2);
            $table->string('method', 20);
            $table->string('status', 16)->default('pending');
            $table->string('reference_number', 100)->nullable();
            $table->unsignedBigInteger('proof_file_id')->nullable();
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->dateTime('processed_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->foreign('payment_id')->references('id')->on('payments');
            $table->foreign('return_id')->references('id')->on('returns');
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('proof_file_id')->references('id')->on('private_files');
            $table->foreign('processed_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement('ALTER TABLE `refunds` ADD CONSTRAINT `refunds_chk_1` CHECK (amount > 0)');
        DB::statement("ALTER TABLE `refunds` ADD CONSTRAINT `refunds_chk_2` CHECK (method IN ('cash','manual_transfer'))");
        DB::statement("ALTER TABLE `refunds` ADD CONSTRAINT `refunds_chk_3` CHECK (status IN ('pending','completed'))");
        DB::statement("ALTER TABLE `refunds` ADD CONSTRAINT `refunds_chk_4` CHECK (status <> 'completed' OR (processed_by IS NOT NULL AND processed_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
