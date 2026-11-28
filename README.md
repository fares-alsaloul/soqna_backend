# خادم سوقنا (Laravel 13)

واجهة API لتطبيق سوقنا ولوحة الإدارة. **API فقط**، ولا واجهات ويب.

- **المعمارية:** `docs/architecture/02-backend.md`
- **عقد API:** `docs/api/openapi-v1.yaml`، وأكواد الأخطاء في `docs/api/error-codes.md`
- **تقرير التأسيس:** `docs/reports/P06-report.md`

## المتطلبات

| الأداة | الإصدار |
|---|---|
| PHP | 8.3 حتى 8.5 (المُختبر: 8.5.12) |
| Composer | 2.x |
| MySQL | 8.0.16 أو أحدث (المُختبر: 8.4.13) |

## التشغيل لأول مرة

كل الأوامر من داخل مجلد `backend/`.

1. ثبّت الحزم:

   ```bash
   composer install
   ```

2. أنشئ ملف البيئة ومفتاح التطبيق:

   ```bash
   cp .env.example .env
   ```

   ```bash
   php artisan key:generate
   ```

3. أنشئ قاعدتي البيانات (التطوير والاختبار) بترميز `utf8mb4`:

   ```sql
   CREATE DATABASE souqna CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
   CREATE DATABASE souqna_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
   ```

   ثم ضع بيانات الاتصال في `.env` (`DB_USERNAME` و`DB_PASSWORD`).

4. شغّل الهجرات والبيانات الأولية:

   ```bash
   php artisan migrate --seed
   ```

   - **البيانات الأولية في كل بيئة:** اللغتان، والعملات الثلاث، والأدوار والصلاحيات، وإعدادات المتجر.
   - **مدير النظام للتطوير:** ضع `ADMIN_SEED_PHONE` و`ADMIN_SEED_PASSWORD` في `.env` قبل التشغيل. إن تُركا فارغين يُتخطى إنشاؤه.
   - **بيانات تجريبية** (أقسام ومنتجات وعمولات ومسوّق) تُضاف فقط عندما `APP_ENV=local`.
   - **إعادة البناء من الصفر:**

     ```bash
     php artisan migrate:fresh --seed
     ```

   - خريطة الجداول والهجرات والنماذج: `docs/database/migrations-map.md`.

5. شغّل الخادم:

   ```bash
   php artisan serve
   ```

   وتحقق من: `http://localhost:8000/api/v1/health`

## الأوامر اليومية

| الأمر | ما يفعله |
|---|---|
| `composer test` | الاختبارات على قاعدة `souqna_testing` (من `phpunit.xml`) |
| `composer lint` | فحص التنسيق بـ Pint دون تعديل |
| `composer format` | تصحيح التنسيق بـ Pint |
| `composer analyse` | التحليل الثابت بـ Larastan (المستوى في `phpstan.neon`) |
| `composer openapi:export` | تصدير مواصفة OpenAPI المولّدة من الكود إلى `storage/api-docs/scramble.json` للمقارنة بالعقد |

**توثيق API التفاعلي** (بيئة local فقط): `http://localhost:8000/docs/api`

## الوحدات (Modules)

الوحدات في `Modules/` خارج `app/`، بحزمة `nwidart/laravel-modules`.

- **إنشاء وحدة:**

  ```bash
  php artisan module:make <Module>
  ```

- **بعد إنشاء وحدة أو تعديل `composer.json` لها:**

  ```bash
  composer dump-autoload
  ```

- القوالب المعدّلة في `stubs/nwidart-stubs/` (مسارات `/api/v1` فارغة، ولا Controller تلقائي).
- **الإعداد:** `config/modules.php`. وحالة كل وحدة في `modules_statuses.json`.
- **الهجرات:** لكل جدول هجرته في `Modules/<Module>/database/migrations/` للوحدة المالكة له. هجرات Laravel الافتراضية فقط تبقى في `database/migrations/`.

## رموز OTP في التطوير

- **لا مزود رسائل حتى الآن.** المرسل الوحيد `OTP_DRIVER=log`، ويكتب الرمز في `storage/logs/otp-dev.log` بدل إرساله. **يرفض العمل في الإنتاج.**
- **`OTP_FIXED_CODE=123456`:** رمز ثابت للتطوير والاختبار. اتركه فارغاً لرموز عشوائية. **يُتجاهل دائماً في الإنتاج.**
- الصلاحية والمحاولات وحدود إعادة الإرسال في `config/souqna.php` (قسم `otp`).

## الطوابير والمهام المجدولة

- **محرك التطوير:** `database` (`QUEUE_CONNECTION=database`)، وجداوله من هجرات Laravel الافتراضية.
- **تشغيل العامل:**

  ```bash
  php artisan queue:work
  ```

- **تشغيل المجدول محلياً:**

  ```bash
  php artisan schedule:work
  ```

- **في الإنتاج:** Supervisor لـ `queue:work`، وCron كل دقيقة لـ `schedule:run`. ويُراجع التحول إلى Redis عند اختيار الاستضافة (P21).

## السجلات

| القناة | الملف | الاستخدام |
|---|---|---|
| `app` (الافتراضية) | `storage/logs/app-*.log` | سجل التطبيق العام |
| `security` | `storage/logs/security-*.log` | أحداث المصادقة والصلاحيات |
| `payments` | `storage/logs/payments-*.log` | الدفع والتحويلات |
| `audit` | `storage/logs/audit-*.log` | نسخة ملف من التدقيق. السجل الرسمي جدول `audit_logs` (P07) |

- **كل القنوات تحجب الحقول الحساسة** (كلمات المرور، والرموز، وOTP، وبيانات البطاقات والحسابات) عبر `App\Logging\RedactSensitiveDataTap`.
- **لكل طلب معرّف** في الرأس `X-Request-Id`، ويظهر في كل سطر سجل للطلب.

## الأسرار

- **`.env` لا يُرفع إلى Git أبداً.** و`.env.example` بقيم فارغة.
- **مفاتيح المزودين** (SMS، واتساب، التخزين) تُضاف في مراحلها، في `.env` فقط.
