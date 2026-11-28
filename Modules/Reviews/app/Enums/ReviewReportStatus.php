<?php

namespace Modules\Reviews\Enums;

/** Allowed values of review_reports.status (CHECK constraint in the migration). */
enum ReviewReportStatus: string
{
    case Open = 'open';
    case Dismissed = 'dismissed';
    case Actioned = 'actioned';
}
