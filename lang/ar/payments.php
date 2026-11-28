<?php

return [
    'methods' => [
        'cod' => 'الدفع عند الاستلام',
        'wallet_transfer' => 'التحويل عبر المحفظة',
    ],
    'method_not_available' => 'طريقة الدفع هذه غير متاحة حالياً.',
    'not_cod' => 'هذا الطلب ليس بالدفع عند الاستلام.',
    'already_paid' => 'هذا الدفع مكتمل.',
    'collection_requires_shipped' => 'يُسجَّل التحصيل فقط لطلب مشحون بانتظار الدفع.',
    'collected_amount_mismatch' => 'المبلغ المحصَّل يجب أن يساوي إجمالي الطلب (:total).',
    'collected_at_future' => 'وقت التحصيل لا يمكن أن يكون في المستقبل.',
    'not_wallet_transfer' => 'هذا الطلب ليس بالتحويل عبر المحفظة.',
    'transfer_under_review' => 'يوجد تحويل لهذا الطلب قيد المراجعة.',
    'transfer_not_pending' => 'هذا التحويل لم يعد بانتظار المراجعة.',
    'rejection_reason_required' => 'رفض التحويل يحتاج سبباً واضحاً.',
    'resubmission_not_allowed' => 'لا يمكن تقديم تحويل آخر لهذا الطلب (الحد :max).',
    'receiving_wallet_inactive' => 'هذه المحفظة غير متاحة لعملة الطلب.',
    'order_not_awaiting_payment' => 'هذا الطلب ليس بانتظار الدفع.',
    'submission_window_closed' => 'انتهت مهلة تقديم التحويل لهذا الطلب.',
    'received_amount_short' => 'لم يصل كامل إجمالي الطلب (:total). ارفض التحويل مع ذكر السبب.',
    'nothing_to_refund' => 'لا يتبقى مبلغ للاسترداد في هذا الدفع.',
    'refund_not_pending' => 'هذا الاسترداد مكتمل مسبقاً.',
    'refund_above_refundable' => 'الاسترداد لا يتجاوز المتبقي القابل للاسترداد (:max).',
    'logo_invalid' => 'الملف ليس صورة صالحة.',
    'logo_too_small' => 'الشعار صغير جداً: :min بكسل على الأقل.',
    'wallet_in_use' => 'لا يمكن حذف محفظة وصلت إليها تحويلات، لأن سجلها مرتبط بها. أوقفها بدلاً من ذلك (أزل «نشطة»).',
];
