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
        Schema::create('reseller_applications', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('full_name', 150);
            $table->string('phone', 20);
            $table->string('city', 100);
            $table->string('email', 190)->nullable();
            $table->json('marketing_channels');
            $table->text('additional_info')->nullable();
            $table->unsignedBigInteger('id_proof_file_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->dateTime('reapply_allowed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
            $table->index(['user_id', 'created_at'], 'idx_reseller_app_user');
            $table->index(['status', 'created_at'], 'idx_reseller_app_status');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('id_proof_file_id')->references('id')->on('private_files');
            $table->foreign('reviewed_by')->references('id')->on('users');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `reseller_applications` ADD CONSTRAINT `reseller_applications_chk_1` CHECK (status IN ('pending','changes_requested','approved','rejected'))");
        DB::statement("ALTER TABLE `reseller_applications` ADD CONSTRAINT `reseller_applications_chk_2` CHECK (status NOT IN ('rejected','changes_requested') OR review_note IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_applications');
    }
};
