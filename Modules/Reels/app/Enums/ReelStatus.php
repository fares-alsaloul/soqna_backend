<?php

namespace Modules\Reels\Enums;

/** Allowed values of reels.status (CHECK constraint in the migration). */
enum ReelStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Hidden = 'hidden';
    case Archived = 'archived';
}
