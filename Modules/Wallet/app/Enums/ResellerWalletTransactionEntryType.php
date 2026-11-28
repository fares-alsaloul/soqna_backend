<?php

namespace Modules\Wallet\Enums;

/** Allowed values of reseller_wallet_transactions.entry_type (CHECK constraint in the migration). */
enum ResellerWalletTransactionEntryType: string
{
    case CommissionCreated = 'commission_created';
    case CommissionApproved = 'commission_approved';
    case CommissionMadeAvailable = 'commission_made_available';
    case CommissionCancelled = 'commission_cancelled';
    case CommissionReversed = 'commission_reversed';
    case Clawback = 'clawback';
    case PayoutReserved = 'payout_reserved';
    case PayoutReleased = 'payout_released';
    case PayoutPaid = 'payout_paid';
    case Adjustment = 'adjustment';
}
