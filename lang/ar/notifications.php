<?php

// نصوص الإشعارات الداخلية وPush (P18). الإشعار المحفوظ يحمل المفتاح والمعاملات، ويُعرض النص بلغة القارئ (D-88).
// إشعارات المسوّق لا تحمل أي بيانات للعميل (D-35، D-50).
return [
    'test' => [
        'title' => 'إشعار تجريبي',
        'body' => 'مرحباً :name.',
    ],
    'order_placed' => [
        'title' => 'استلمنا طلبك',
        'body' => 'استلمنا طلبك :order بإجمالي :total.',
    ],
    'order_status' => [
        'title' => 'تحديث الطلب',
        'body' => 'طلبك :order :status.',
    ],
    'order_delivered_paid' => [
        'title' => 'تم تسليم طلبك',
        'body' => 'تم تسليم طلبك :order وتسجيل الدفع. شكراً لك!',
    ],
    'payment_confirmed' => [
        'title' => 'تم تأكيد الدفع',
        'body' => 'أكّدنا تحويلك بمبلغ :total للطلب :order.',
    ],
    'transfer_rejected' => [
        'title' => 'لم يُقبل التحويل',
        'body' => 'لم يُقبل تحويلك للطلب :order: :reason. يمكنك تقديمه من جديد.',
    ],
    'refund_completed' => [
        'title' => 'تم الاسترداد',
        'body' => 'أعدنا لك :amount عن الطلب :order.',
    ],
    'reseller_approved' => [
        'title' => 'أصبحت مسوّقاً',
        'body' => 'قُبل طلبك. شارك روابط المنتجات واكسب العمولات.',
    ],
    'reseller_rejected' => [
        'title' => 'لم يُقبل طلبك',
        'body' => 'لم يُقبل طلب الانضمام: :reason',
    ],
    'reseller_changes_requested' => [
        'title' => 'مطلوب تعديل',
        'body' => 'يرجى تعديل طلب الانضمام: :reason',
    ],
    'attributed_order' => [
        'title' => 'طلب جديد عبر رابطك',
        'body' => 'طلب جديد عبر رابطك: :product × :quantity.',
    ],
    'commission_approved' => [
        'title' => 'اعتُمدت عمولة',
        'body' => ':amount عن :product، بانتظار انتهاء فترة الإرجاع.',
    ],
    'commission_available' => [
        'title' => 'عمولة متاحة',
        'body' => ':amount عن :product متاحة الآن للسحب.',
    ],
    'commission_cancelled' => [
        'title' => 'أُلغيت عمولة',
        'body' => 'أُلغيت العمولة عن :product.',
    ],
    'commission_reversed' => [
        'title' => 'عُكست عمولة',
        'body' => 'عُكست العمولة عن :product بعد إرجاع.',
    ],
    'payout_approved' => [
        'title' => 'اعتُمد السحب',
        'body' => 'اعتُمد سحبك بمبلغ :amount وسيُحوَّل.',
    ],
    'payout_rejected' => [
        'title' => 'لم يُعتمد السحب',
        'body' => 'لم يُعتمد سحبك بمبلغ :amount: :reason. عاد المبلغ متاحاً.',
    ],
    'payout_paid' => [
        'title' => 'تم تحويل السحب',
        'body' => 'حُوِّل سحبك بمبلغ :amount.',
    ],
    'payout_failed' => [
        'title' => 'فشل تحويل السحب',
        'body' => 'فشل تحويل :amount: :reason. عاد المبلغ متاحاً.',
    ],
    'staff_application_submitted' => [
        'title' => 'طلب انضمام جديد',
        'body' => 'طلب انضمام مسوّق بانتظار المراجعة.',
    ],
    'staff_transfer_submitted' => [
        'title' => 'تحويل للتحقق',
        'body' => 'تحويل عبر المحفظة بمبلغ :amount بانتظار التحقق.',
    ],
    'staff_payout_requested' => [
        'title' => 'طلب سحب جديد',
        'body' => 'طلب سحب بمبلغ :amount بانتظار المراجعة.',
    ],
    'staff_commission_rate_missing' => [
        'title' => 'سعر صرف مفقود',
        'body' => 'طلب منسوب بعملة :currency بلا مبلغ عمولة: أضف سعر صرف.',
    ],
    'special_request_offered' => [
        'title' => 'وجدنا ما طلبته',
        'body' => 'عرض لطلبك الخاص: :price، ويتوفر خلال :days يوم. افتح الطلب لقبوله أو رفضه.',
    ],
    'special_request_unavailable' => [
        'title' => 'تعذّر توفير طلبك',
        'body' => 'لم نتمكن من توفير طلبك الخاص: :note',
    ],
    'special_request_fulfilled' => [
        'title' => 'طلبك صار متاحاً',
        'body' => 'أضفنا المنتج الذي طلبته (:request). افتحه واطلبه كأي منتج.',
    ],
    'special_request_accepted' => [
        'title' => 'قبول عرض طلب خاص',
        'body' => 'قبل العميل العرض على الطلب الخاص :request. أضف المنتج للكتالوج واربطه بالطلب.',
    ],
    'special_request_declined' => [
        'title' => 'رفض عرض طلب خاص',
        'body' => 'رفض العميل العرض على الطلب الخاص :request.',
    ],
    'staff_order_placed' => [
        'title' => 'طلب جديد',
        'body' => 'طلب جديد :number بمبلغ :amount.',
    ],
    'staff_order_cancelled' => [
        'title' => 'العميل ألغى طلباً',
        'body' => 'ألغى العميل الطلب :number. السبب: :reason',
    ],
    'staff_delivery_refused' => [
        'title' => 'رُفض الاستلام',
        'body' => 'رفض العميل استلام الطلب :number.',
    ],
    'staff_stock_low' => [
        'title' => 'المخزون قارب على النفاد',
        'body' => 'بقي :available من «:product».',
    ],
    'staff_stock_out' => [
        'title' => 'نفد المخزون',
        'body' => 'نفدت كمية «:product»، وأُخفي عن العملاء حتى تضيف كمية.',
    ],
    'staff_special_request' => [
        'title' => 'طلب خاص جديد',
        'body' => 'عميل يبحث عن منتج غير موجود. افتح الطلب للرد عليه.',
    ],
    'staff_review_reported' => [
        'title' => 'بلاغ عن تقييم',
        'body' => 'أبلغ مستخدم عن تقييم يحتاج مراجعة.',
    ],
    'statuses' => [
        'pending_payment' => 'بانتظار الدفع',
        'confirmed' => 'مؤكَّد',
        'preparing' => 'قيد التجهيز',
        'shipped' => 'في الطريق إليك',
        'delivered' => 'تم التسليم',
        'cancelled' => 'ملغى',
        'delivery_refused' => 'رُفض الاستلام',
    ],
];
