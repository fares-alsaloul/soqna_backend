<?php

namespace Modules\Assistant\Enums;

/** Allowed values of ai_assistant_usage.query_type (CHECK constraint in the migration). */
enum AiAssistantUsageQueryType: string
{
    case Text = 'text';
    case Image = 'image';
    case TextImage = 'text_image';
}
