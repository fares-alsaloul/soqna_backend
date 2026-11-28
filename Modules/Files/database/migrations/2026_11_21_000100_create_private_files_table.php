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
        Schema::create('private_files', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('purpose', 32);
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->dateTime('delete_after')->nullable();
            $table->dateTime('purged_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['sha256'], 'idx_private_files_sha256');
            $table->index(['delete_after'], 'idx_private_files_delete_after');
            $table->foreign('uploaded_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `private_files` ADD CONSTRAINT `private_files_chk_1` CHECK (purpose IN ('payment_transfer_proof','payout_transfer_proof','reseller_id_proof', 'special_request_image','ai_assistant_image','product_import'))");
        DB::statement('ALTER TABLE `private_files` ADD CONSTRAINT `private_files_chk_2` CHECK (size_bytes > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('private_files');
    }
};
