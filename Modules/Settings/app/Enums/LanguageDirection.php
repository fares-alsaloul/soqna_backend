<?php

namespace Modules\Settings\Enums;

/** Allowed values of languages.direction (CHECK constraint in the migration). */
enum LanguageDirection: string
{
    case Rtl = 'rtl';
    case Ltr = 'ltr';
}
