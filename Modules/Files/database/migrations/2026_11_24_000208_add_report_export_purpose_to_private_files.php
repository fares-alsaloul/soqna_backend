<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// P20 change request on P02 (approved by the owner on 2026-11-24, decisions batch 22, D-154):
// private_files.purpose gains 'report_export' for CSV report exports (private, short-lived signed link).
return new class extends Migration
{
    private const BEFORE = "'payment_transfer_proof','payout_transfer_proof','reseller_id_proof', 'special_request_image','ai_assistant_image','product_import'";

    public function up(): void
    {
        DB::statement('ALTER TABLE `private_files` DROP CHECK `private_files_chk_1`');
        DB::statement('ALTER TABLE `private_files` ADD CONSTRAINT `private_files_chk_1` CHECK (purpose IN ('.self::BEFORE.",'report_export'))");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM `private_files` WHERE purpose = 'report_export'");
        DB::statement('ALTER TABLE `private_files` DROP CHECK `private_files_chk_1`');
        DB::statement('ALTER TABLE `private_files` ADD CONSTRAINT `private_files_chk_1` CHECK (purpose IN ('.self::BEFORE.'))');
    }
};
