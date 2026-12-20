# کتابخانه قوانین نگارش و تولید محتوا

این پوشه محل تجمیع و نگهداری نسخه مرجع قوانین و منطق تولید محتوا برای Content Studio است.

## وضعیت انتقال

ساختار مقصد و فهرست منابع مشخص شده است؛ اما **محتوای فایل‌های مبدأ هنوز منتقل نشده است**. مخزن مبدأ `lexounwp-eng/s` در دسترسی فعلی GitHub با پاسخ 404 مواجه می‌شود. تا زمان فراهم شدن دسترسی یا دریافت آرشیو `s-main`، نباید محتوای فایل‌ها بازسازی یا حدس زده شود.

## اولویت بررسی منابع

این سه فایل هسته اصلی قواعد هستند و باید پیش از بقیه بررسی شوند:

1. `modules/wordpress_publishing/services/ArticlePublisher.php` — پرامپت و قواعد تولید متن کامل مقاله.
2. `modules/user-management/operations_api.php` — تولید موضوع و نسخه‌های تیتر مقاله و شبکه اجتماعی.
3. `modules/user-management/title_rules.php` — قواعد مشترک تیترنویسی.

## فهرست کامل منابع مبدأ

### ۱. هسته تولید موضوع، تیتر و مقاله

- `modules/user-management/operations_api.php`
- `modules/user-management/title_rules.php`
- `modules/model-title-test/run.php`
- `modules/user-management/title_feedback_api.php`
- `modules/wordpress_publishing/services/TopicPlanner.php`
- `modules/wordpress_publishing/services/ArticlePublisher.php`
- `modules/wordpress_publishing/publish.php`
- `modules/user-management/keyword-bank_generate.php`

### ۲. تنظیمات و پایگاه دانش مؤثر بر محتوا

- `modules/wordpress_publishing/index.php`
- `modules/wordpress_publishing/settings.php`
- `modules/knowledge_base/documents.php`
- `modules/knowledge_base/images.php`

### ۳. مستندات استاندارد و تصمیم‌های مالک محصول

- `documents/02-CONTENT-GENERATION-STANDARDS.md`
- `documents/10-CONTENT-OPERATIONS-WORKFLOW.md`
- `documents/11-WORDPRESS-PUBLISHING-PIPELINE.md`
- `documents/15-KNOWLEDGE-BASE-IMAGES-AND-PREPARED-MESSAGES.md`
- `documents/16-AI-MODEL-ROUTING-SCORING-AND-TESTING.md`
- `documents/26-OWNER-DECISIONS-AND-PRODUCT-RULEBOOK.md`
- `documents/27-NEW-MODEL-BLINDSPOTS-AND-CONTEXT.md`
- `CONTENT_GENERATION_STANDARDS.md`

### ۴. مراحل مکمل تولید و انتشار

- `modules/wordpress_publishing/services/TaxonomyAssigner.php` — انتخاب دسته‌بندی و برچسب.
- `modules/wordpress_publishing/services/ExternalLinkResearch.php` — تحقیق منابع و لینک‌های خارجی.
- `modules/wordpress_credentials/generate_caption.php` — تولید کپشن شبکه اجتماعی.
- `modules/wordpress_credentials/generate_image.php` — تولید پرامپت تصویر.

## ساختار مقصد پس از دریافت منابع

فایل‌ها باید با حفظ مسیر و نام اصلی، در گروه‌های موضوعی زیر کپی و مستندسازی شوند:

- `core/` — عملیات تولید، قواعد تیتر، برنامه‌ریز موضوع و ناشر مقاله.
- `support/` — بانک کلیدواژه، بازخورد تیتر، آزمون مدل و تنظیمات.
- `knowledge-base/` — اسناد و تصاویر مرجع.
- `publishing/` — انتشار، دسته‌بندی و تحقیق لینک خارجی.
- `social-and-image/` — کپشن و پرامپت تصویر.
- `reference-documents/` — استانداردها، گردش‌کارها و تصمیم‌های محصول.

در زمان انتقال، فایل‌های PHP باید به‌عنوان **منبع استخراج قواعد و رفتار** نگهداری شوند؛ وابستگی‌های اجرایی ابزار مبدأ نباید وارد CMS آکام‌پک شوند.

## تعارض سقف طول عنوان

در منابع معرفی‌شده، سقف عنوان در مسیر عملیات ۶۰ نویسه و در مسیر انتشار وردپرس ۵۵ نویسه گزارش شده است. این اختلاف هنوز از روی کد بررسی نشده و نباید پیش از مشاهده هر دو مسیر اصلاح شود. پس از دریافت منابع باید موارد زیر مشخص شوند:

1. واحد شمارش واقعی (نویسه یونیکد، بایت یا روش دیگر).
2. محدودیت عنوان در مرحله تولید، ذخیره، اعتبارسنجی و انتشار.
3. محدودیت واقعی WordPress یا افزونه‌های مقصد.
4. رفتار عنوان فارسی، نیم‌فاصله و نشانه‌گذاری.
5. قاعده واحد نهایی و آزمون‌های رگرسیون متناظر.

## قواعد انتقال و نگهداری

- نسخه اصلی هر منبع، مسیر مبدأ و زمان/شناسه نسخه در زمان انتقال ثبت شود.
- متن قوانین از منطق اجرایی و جزئیات اتصال به سرویس‌ها تفکیک شود.
- قوانین مشترک تیتر فقط یک مرجع داشته باشند؛ مسیرهای مختلف باید به همان مرجع ارجاع دهند.
- هیچ محدودیت عددی، الزام سئویی یا قاعده نگارشی بدون منبع معتبر اضافه نشود.
- در صورت تعارض بین کد، مستندات و تصمیم‌های مالک محصول، تعارض ثبت شود و بدون تصمیم روشن، یکی به‌عنوان قانون قطعی معرفی نشود.
- پس از انتقال، ارجاعات `WRITING_RULES.md`، `PRODUCTION_WORKFLOW.md` و سفارش‌های Content Studio باید به این کتابخانه متصل شوند.
