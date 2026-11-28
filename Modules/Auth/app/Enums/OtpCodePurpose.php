<?php

namespace Modules\Auth\Enums;

/** Allowed values of otp_codes.purpose (CHECK constraint in the migration). */
enum OtpCodePurpose: string
{
    case Register = 'register';
    case PasswordReset = 'password_reset';
    case PayoutAccountChange = 'payout_account_change';
    case GuestCheckout = 'guest_checkout'; // D-166
}
