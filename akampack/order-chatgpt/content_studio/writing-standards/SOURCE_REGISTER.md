# ثبت منابع و یافته‌های اولیه

## مبدأ و روش انتقال

مخزن مبدأ و مقصد هر دو `akampackwp-ops/site` و شاخه `main` هستند. مبدأ فایل‌ها زیر `s/` و مقصد کپی مرجع زیر `akampack/order-chatgpt/content_studio/writing-standards/source/` است.

فایل‌های زیر از محتوای واقعی GitHub دریافت و با حفظ متن و مسیر نسبی کپی شده‌اند.

## فایل‌های منتقل‌شده

| مسیر مبدأ | مسیر مقصد |
|---|---|
| `s/modules/user-management/operations_api.php` | `source/modules/user-management/operations_api.php` |
| `s/modules/user-management/title_rules.php` | `source/modules/user-management/title_rules.php` |
| `s/modules/model-title-test/run.php` | `source/modules/model-title-test/run.php` |
| `s/modules/user-management/title_feedback_api.php` | `source/modules/user-management/title_feedback_api.php` |
| `s/modules/wordpress_publishing/services/TopicPlanner.php` | `source/modules/wordpress_publishing/services/TopicPlanner.php` |
| `s/modules/wordpress_publishing/services/ArticlePublisher.php` | `source/modules/wordpress_publishing/services/ArticlePublisher.php` |
| `s/modules/wordpress_publishing/publish.php` | `source/modules/wordpress_publishing/publish.php` |
| `s/modules/user-management/keyword-bank_generate.php` | `source/modules/user-management/keyword-bank_generate.php` |
| `s/modules/wordpress_publishing/index.php` | `source/modules/wordpress_publishing/index.php` |
| `s/modules/wordpress_publishing/settings.php` | `source/modules/wordpress_publishing/settings.php` |
| `s/modules/knowledge_base/documents.php` | `source/modules/knowledge_base/documents.php` |
| `s/modules/knowledge_base/images.php` | `source/modules/knowledge_base/images.php` |
| `s/modules/wordpress_publishing/services/TaxonomyAssigner.php` | `source/modules/wordpress_publishing/services/TaxonomyAssigner.php` |
| `s/modules/wordpress_publishing/services/ExternalLinkResearch.php` | `source/modules/wordpress_publishing/services/ExternalLinkResearch.php` |
| `s/modules/wordpress_credentials/generate_caption.php` | `source/modules/wordpress_credentials/generate_caption.php` |
| `s/modules/wordpress_credentials/generate_image.php` | `source/modules/wordpress_credentials/generate_image.php` |

## اسناد Markdown پیدا نشده

در بررسی کامل درخت شاخه `main`، هیچ‌یک از نام‌های زیر در مسیرهای اعلام‌شده و نیز با همان نام فایل در کل درخت مخزن پیدا نشدند:

- `s/documents/02-CONTENT-GENERATION-STANDARDS.md`
- `s/documents/10-CONTENT-OPERATIONS-WORKFLOW.md`
- `s/documents/11-WORDPRESS-PUBLISHING-PIPELINE.md`
- `s/documents/15-KNOWLEDGE-BASE-IMAGES-AND-PREPARED-MESSAGES.md`
- `s/documents/16-AI-MODEL-ROUTING-SCORING-AND-TESTING.md`
- `s/documents/26-OWNER-DECISIONS-AND-PRODUCT-RULEBOOK.md`
- `s/documents/27-NEW-MODEL-BLINDSPOTS-AND-CONTEXT.md`
- `s/CONTENT_GENERATION_STANDARDS.md`

این موارد «پیدا نشده» هستند، نه اینکه قطعاً در هیچ نسخه یا شاخه دیگری وجود نداشته باشند. برای انتقال آن‌ها باید مسیر/شاخه صحیح مشخص شود یا در آرشیو پروژه ارائه شوند.

## یافته مهم: اختلاف سقف عنوان

بررسی کدهای واقعی نشان می‌دهد اختلاف صرفاً در توضیحات نیست و در مسیرهای اجرایی نیز وجود دارد:

1. در `s/modules/user-management/operations_api.php`، پرامپت تولید موضوع و تیتر در خط ۷۴۶ می‌گوید تیتر وردپرس باید از ابتدا حداکثر **۶۰ نویسه** با احتساب فاصله و نشانه‌گذاری باشد.
2. در `s/modules/user-management/title_rules.php`، قاعده مشترک در خط ۷ می‌گوید سقف قطعی **۶۰ نویسه** و بازه مطلوب ۴۵ تا ۶۰ است.
3. در `s/modules/wordpress_publishing/services/TopicPlanner.php`، اعتبارسنجی عنوان موضوع در خطوط ۱۵۰ تا ۱۵۲ طول را با `mb_strlen(..., 'UTF-8')` می‌سنجد و مقادیر بیشتر از **۵۵ نویسه** را رد می‌کند.
4. در `s/modules/wordpress_publishing/services/ArticlePublisher.php`، پس از تولید مقاله، عنوان در خط ۵۹۲ با `mb_substr(..., 0, 55, 'UTF-8')` به **۵۵ نویسه** بریده می‌شود.

### نتیجه فنی فعلی

- قاعده مشترک و تولید عملیات: ۶۰ نویسه.
- مسیر صف برنامه‌ریزی موضوع: حداکثر ۵۵ نویسه.
- مسیر تولید/انتشار مقاله: عنوان نهایی به ۵۵ نویسه بریده می‌شود.
- شمارش در مسیرهای ۵۵ نویسه‌ای با توابع چندبایتی UTF-8 انجام می‌شود؛ عملیات و قواعد مشترک در متن پرامپت سقف را بیان می‌کنند و باید محل اعتبارسنجی سمت عملیات نیز جداگانه بررسی شود.

بنابراین عنوان ۵۶ تا ۶۰ نویسه ممکن است در مرحله تولید عملیات مجاز باشد اما در صف TopicPlanner رد شود یا در ArticlePublisher بی‌صدا کوتاه شود. این ناسازگاری باید در طراحی Content Studio حل شود.

### تصمیم لازم؛ هنوز اعمال نشده

تا زمانی که محدودیت مقصد و تصمیم مالک محصول روشن نشده، هیچ‌یک از اعداد ۵۵ یا ۶۰ را به‌عنوان استاندارد نهایی Content Studio انتخاب نمی‌کنیم. پیشنهاد بررسی بعدی:

- مشخص شود آیا ۵۵ محدودیت واقعی WordPress/قالب/افزونه است یا صرفاً تصمیم قدیمی برنامه.
- اگر محدودیت فنی وجود ندارد، یک سقف واحد در تولید، صف، اعتبارسنجی و انتشار تعریف شود.
- به‌جای بریدن بی‌صدای عنوان، عنوان خارج از سقف باید با پیام روشن رد و برای بازنویسی برگردانده شود.
- آزمون فارسی با نیم‌فاصله، فاصله، اعراب و نشانه‌گذاری اضافه شود تا تعریف «نویسه» در همه مسیرها یکسان باشد.

## وضعیت بررسی

- انتقال ۱۶ فایل PHP: انجام شد.
- تأیید اولیه سه فایل اصلی: انجام شد.
- تطبیق دقیق تمام پرامپت‌ها و قواعد همه فایل‌های اجرایی: ادامه‌دار.
- دریافت هشت سند Markdown مفقود: باز.
- تبدیل یافته‌ها به قواعد مستقل Content Studio و اتصال آن‌ها به سفارش‌ها: باز.
