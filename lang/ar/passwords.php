<?php

// Laravel's password broker lines. Souqna resets passwords with an OTP by phone (AuthService), so these are
// kept only so that no Arabic line is missing.
return [
    'reset' => 'تمت إعادة تعيين كلمة المرور.',
    'sent' => 'أرسلنا رابط إعادة تعيين كلمة المرور.',
    'throttled' => 'يرجى الانتظار قبل المحاولة مرة أخرى.',
    'token' => 'رمز إعادة تعيين كلمة المرور غير صالح.',
    'user' => 'لا يوجد مستخدم بهذه البيانات.',
];
