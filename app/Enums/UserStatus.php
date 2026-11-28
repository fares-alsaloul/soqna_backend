<?php

namespace App\Enums;

/** Allowed values of users.status (CHECK constraint in the migration). */
enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
