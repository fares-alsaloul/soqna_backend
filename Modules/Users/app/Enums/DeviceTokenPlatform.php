<?php

namespace Modules\Users\Enums;

/** Allowed values of device_tokens.platform (CHECK constraint in the migration). */
enum DeviceTokenPlatform: string
{
    case Android = 'android';
    case Ios = 'ios';
}
