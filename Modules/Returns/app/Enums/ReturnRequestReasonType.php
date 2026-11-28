<?php

namespace Modules\Returns\Enums;

/** Allowed values of returns.reason_type (CHECK constraint in the migration). */
enum ReturnRequestReasonType: string
{
    case Defect = 'defect';
    case WrongItem = 'wrong_item';
    case ChangeOfMind = 'change_of_mind';
    case Other = 'other';
}
