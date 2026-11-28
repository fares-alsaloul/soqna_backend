<?php

// رسائل الأخطاء العامة (docs/api/error-codes.md §1). المفاتيح تطابق ErrorCode::translationKey().
return [
    'validation_failed' => 'البيانات المرسلة غير صحيحة.',
    'unauthenticated' => 'يرجى تسجيل الدخول للمتابعة.',
    'forbidden' => 'لا تملك صلاحية تنفيذ هذا الإجراء.',
    'not_found' => 'العنصر المطلوب غير موجود.',
    'too_many_requests' => 'طلبات كثيرة. يرجى المحاولة لاحقاً.',
    'duplicate_request' => 'هذا الطلب أُرسل سابقاً ببيانات مختلفة.',
    'conflict_state' => 'هذا الإجراء غير مسموح في الحالة الحالية.',
    'server_error' => 'حدث خطأ غير متوقع. يرجى المحاولة لاحقاً.',
    'request_failed' => 'تعذّر تنفيذ الطلب.',
];
