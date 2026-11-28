<?php

namespace Modules\Files\Enums;

/** Allowed values of private_files.purpose (CHECK constraint in the migration). */
enum PrivateFilePurpose: string
{
    case PaymentTransferProof = 'payment_transfer_proof';
    case PayoutTransferProof = 'payout_transfer_proof';
    case ResellerIdProof = 'reseller_id_proof';
    case SpecialRequestImage = 'special_request_image';
    case AiAssistantImage = 'ai_assistant_image';
    case ProductImport = 'product_import';
    case ReportExport = 'report_export';
}
