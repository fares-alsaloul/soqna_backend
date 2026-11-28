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
        Schema::create('product_imports', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('file_id');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('success_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->unsignedBigInteger('created_by');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('created_at');
            $table->foreign('file_id')->references('id')->on('private_files');
            $table->foreign('created_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `product_imports` ADD CONSTRAINT `product_imports_chk_1` CHECK (status IN ('pending','processing','completed','failed'))");
        DB::statement('ALTER TABLE `product_imports` ADD CONSTRAINT `product_imports_chk_2` CHECK (success_rows + failed_rows <= total_rows)');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_imports');
    }
};
