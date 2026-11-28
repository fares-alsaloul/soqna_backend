<?php

namespace Modules\Returns\Enums;

/** Allowed values of disputes.status (CHECK constraint in the migration). */
enum DisputeStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
