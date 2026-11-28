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
        Schema::create('ai_assistant_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('query_type', 12);
            $table->string('query_text', 1000)->nullable();
            $table->unsignedBigInteger('image_file_id')->nullable();
            $table->string('provider', 64)->nullable();
            $table->json('result_product_ids')->nullable();
            $table->decimal('cost_amount', 18, 6)->nullable();
            $table->char('cost_currency', 3)->nullable();
            $table->unsignedBigInteger('suggested_special_request_id')->nullable();
            $table->dateTime('created_at');
            $table->index(['user_id', 'created_at'], 'idx_ai_usage_user_day');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('image_file_id')->references('id')->on('private_files');
            $table->foreign('cost_currency')->references('code')->on('currencies');
            $table->foreign('suggested_special_request_id')->references('id')->on('special_requests');
        });

        // CHECK constraints (no native Blueprint support). Dropped with the table in down().
        DB::statement("ALTER TABLE `ai_assistant_usage` ADD CONSTRAINT `ai_assistant_usage_chk_1` CHECK (query_type IN ('text','image','text_image'))");
        DB::statement("ALTER TABLE `ai_assistant_usage` ADD CONSTRAINT `ai_assistant_usage_chk_2` CHECK (query_type = 'text' OR image_file_id IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_assistant_usage');
    }
};
