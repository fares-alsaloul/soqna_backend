<?php

namespace Modules\Settings\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Settings\Models\StoreSetting;

/**
 * Store settings. Only values recorded in docs/decisions-log.md are filled.
 * Settings of open questions exist with a NULL value: the feature that needs them stays off
 * until the owner sets a value (CLAUDE.md §2.2, docs/database/design-decisions.md).
 *
 * Re-running adds missing keys and fills keys that are still NULL once decided; it never overwrites a value an admin set.
 */
class StoreSettingSeeder extends Seeder
{
    /** @var array<string, array{value: mixed, description: string}> */
    public const SETTINGS = [
        // Decided values.
        // Affiliate settings approved by the owner on 2026-11-22 (D-93 to D-95).
        'promotions.banner_interval_seconds' => ['value' => 5, 'description' => 'مدة عرض كل بانر في شريط الصفحة الرئيسية قبل الانتقال التلقائي، بالثواني (D-168)'],
        'referrals.validity_days' => ['value' => 30, 'description' => 'مدة صلاحية الإحالة بالأيام من آخر نقرة مؤهلة (D-93)'],
        'referrals.multi_reseller_policy' => ['value' => 'last_click', 'description' => 'الإسناد عند تعدد المسوّقين: آخر نقرة مؤهلة، لكل منتج (D-94)'],
        'referrals.click_dedup_minutes' => ['value' => 30, 'description' => 'نافذة إزالة تكرار النقرات لكل زائر ورابط بالدقائق (P12، 2026-11-22)'],
        'referrals.click_rate_limit_per_minute' => ['value' => 60, 'description' => 'حد طلبات نقطة النقر العامة لكل IP في الدقيقة (P12، 2026-11-22)'],
        'referrals.code_attempts_per_hour' => ['value' => 10, 'description' => 'المحاولات الخاطئة للرمز القصير لكل زائر أو IP في الساعة (P12، 2026-11-22)'],
        'referrals.crawler_user_agents' => ['value' => [
            'facebookexternalhit', 'facebookcatalog', 'Facebot', 'WhatsApp', 'TelegramBot', 'Twitterbot', 'LinkedInBot',
            'Slackbot', 'Discordbot', 'SkypeUriPreview', 'Pinterest', 'Googlebot', 'bingbot', 'Applebot', 'Snapchat',
            'Viber', 'redditbot', 'Embedly', 'vkShare', 'W3C_Validator',
        ], 'description' => 'برامج معاينة الروابط: تأخذ وسوم الصفحة فقط بلا نقرة ولا إسناد (P12b، 2026-11-23)'],
        'commissions.return_period_days' => ['value' => 7, 'description' => 'أيام بعد التسليم قبل إتاحة العمولة (D-95)'],
        'resellers.reapply_after_days' => ['value' => 7, 'description' => 'إعادة تقديم طلب الانضمام بعد 7 أيام من الرفض (D-34)'],
        'payments.online_timeout_minutes' => ['value' => 30, 'description' => 'مهلة الدفع الإلكتروني بالدقائق (D-31). للبوابة الآلية بعد P28'],

        // Open questions: no value until the owner decides.
        'payments.transfer_submission_minutes' => ['value' => 1440, 'description' => 'مهلة تقديم الرقم المرجعي والإثبات بالدقائق من إنشاء الطلب، ثم يُلغى الطلب (D-100)'],
        'payments.transfer_review_minutes' => ['value' => null, 'description' => 'مدة انتظار مراجعة التحويل. بلا قيمة = لا مهلة للمراجعة (D-100)'],
        'inventory.transfer_reservation_minutes' => ['value' => null, 'description' => 'حجز المخزون أثناء انتظار التحويل. بلا قيمة = يبقى محجوزاً حتى الاعتماد أو الإلغاء (D-100)'],
        'payments.transfer_resubmission' => ['value' => ['max_attempts' => 3], 'description' => 'عدد محاولات تقديم التحويل للطلب الواحد، ضمن مهلة التقديم (D-101)'],
        'orders.cod_max_amount' => ['value' => null, 'description' => 'حد قيمة طلب الدفع عند الاستلام لكل عملة، إن ضُبط (D-53)'],
        'orders.cod_confirmation_enabled' => ['value' => null, 'description' => 'خطوة تأكيد طلب COD قبل التجهيز (D-63)'],
        'payouts.rules' => ['value' => null, 'description' => 'شروط السحب والحدود والرسوم (U-04، قيد الدراسة)'],
        'support.whatsapp' => ['value' => null, 'description' => 'رقم واتساب الدعم بصيغة دولية، مثل +9677xxxxxxxx (D-37، D-137)'],
        'support.faq' => ['value' => null, 'description' => 'الأسئلة الشائعة: قائمة {question: {ar, en}, answer: {ar, en}} (D-137)'],
        'support.pages' => ['value' => null, 'description' => 'صفحات المساعدة: قائمة {slug, title: {ar, en}, body: {ar, en}}، مثل من نحن وسياسة الإرجاع والشروط والخصوصية (D-137)'],
        'payouts.four_eyes' => ['value' => false, 'description' => 'فصل المهام: من اعتمد السحب لا يؤكد دفعه (D-124). معطّل افتراضياً'],
        'files.private_retention_days' => ['value' => null, 'description' => 'مدة الاحتفاظ بالملفات الخاصة قبل حذفها (P-9)'],
        'special_requests.max_open_per_user' => ['value' => 3, 'description' => 'حد الطلبات الخاصة المفتوحة لكل عميل (D-76، D-138)'],
        'special_requests.offer_response_days' => ['value' => 3, 'description' => 'مهلة رد العميل على عرض الطلب الخاص بالأيام، إن لم يحدد الموظف غيرها (D-139)'],
        'assistant.daily_limit_per_user' => ['value' => null, 'description' => 'الحد اليومي للمساعد الذكي لكل مستخدم (D-78)'],
        'reels.max_duration_seconds' => ['value' => 60, 'description' => 'الحد الأقصى لمدة الريل بالثواني (D-145)'],
        'reels.max_size_mb' => ['value' => 50, 'description' => 'الحد الأقصى لحجم مقطع الريل بالميغابايت (D-145)'],
        'reels.view_dedup_minutes' => ['value' => 30, 'description' => 'لا تُحسب مشاهدة ثانية للمستخدم أو الزائر نفسه للمقطع نفسه خلال هذه الدقائق (D-147)'],
        'app.min_version_android' => ['value' => null, 'description' => 'أدنى إصدار مدعوم لتطبيق أندرويد، مثل 1.0.0. بلا قيمة = لا حد (D-155)'],
        'app.min_version_ios' => ['value' => null, 'description' => 'أدنى إصدار مدعوم لتطبيق iOS. بلا قيمة = لا حد (D-155)'],
        'app.maintenance' => ['value' => ['enabled' => false, 'message' => null], 'description' => 'وضع الصيانة للتطبيق ورسالته بالعربية والإنجليزية (D-155)'],
    ];

    public function run(): void
    {
        foreach (self::SETTINGS as $key => $setting) {
            $row = StoreSetting::query()->firstOrCreate(['setting_key' => $key], $setting);

            // A setting created empty while its question was open gets the value once it is decided.
            if ($row->value === null && $setting['value'] !== null) {
                $row->forceFill(['value' => $setting['value'], 'description' => $setting['description']])->save();
            }
        }
    }
}
