<?php

return [

    // Laravel defaults.
    'failed' => 'These credentials do not match our records.',
    'password' => 'The provided password is incorrect.',
    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',

    // Error codes (docs/api/error-codes.md §2).
    'invalid_credentials' => 'The phone number or password is incorrect.',
    'account_suspended' => 'This account is suspended. Please contact customer service.',
    'otp_invalid' => 'The verification code is incorrect.',
    'otp_expired' => 'The verification code has expired. Please request a new one.',
    'otp_attempts_exceeded' => 'Too many wrong codes. Please request a new code later.',
    'phone_already_registered' => 'This phone number is already registered. Please sign in.',
    'admin_access_denied' => 'This account cannot access the admin panel.',
    'login_locked' => 'Too many failed attempts. Please try again in :minutes minutes.',
    'phone_country_not_supported' => 'Phone numbers from this country are not supported yet.',

    // Messages.
    'otp_sent' => 'A verification code has been sent.',
    'reset_otp_sent' => 'If this number is registered, a verification code has been sent.',
    'registered' => 'Your account has been created.',
    'logged_in' => 'Signed in.',
    'logged_out' => 'Signed out.',
    'password_reset' => 'Your password has been changed. Please sign in again.',
    'password_changed' => 'Your password has been changed.',

];
