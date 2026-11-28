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
        Schema::create('product_import_errors', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->unsignedInteger('source_row');
            $table->string('column_name', 100)->nullable();
            $table->string('message', 500);
            $table->dateTime('created_at');
            $table->index(['import_id', 'source_row'], 'idx_import_errors');
            $table->foreign('import_id')->references('id')->on('product_imports');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_import_errors');
    }
};
