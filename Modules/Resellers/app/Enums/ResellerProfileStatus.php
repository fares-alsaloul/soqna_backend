<?php

namespace Modules\Resellers\Enums;

/** Allowed values of reseller_profiles.status (CHECK constraint in the migration). */
enum ResellerProfileStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
