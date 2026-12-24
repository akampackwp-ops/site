# ثبت منابع و یافته‌های پاک‌سازی

## مبدأ و روش انتقال
مخزن مبدأ و مقصد هر دو akampackwp-ops/site و شاخه main هستند. مبدأ فایل‌ها زیر s/ است؛ مقصد کپی خام، مسیر نسبی `writing-standards/source/` در کنار همین سند و در نصب جاری است.

## فایل‌های منتقل‌شده
| مسیر مبدأ | مسیر مقصد |
|---|---|
| s/modules/user-management/operations_api.php | source/modules/user-management/operations_api.php |
| s/modules/user-management/title_rules.php | source/modules/user-management/title_rules.php |
| s/modules/model-title-test/run.php | source/modules/model-title-test/run.php |
| s/modules/user-management/title_feedback_api.php | source/modules/user-management/title_feedback_api.php |
| s/modules/wordpress_publishing/services/TopicPlanner.php | source/modules/wordpress_publishing/services/TopicPlanner.php |
| s/modules/wordpress_publishing/services/ArticlePublisher.php | source/modules/wordpress_publishing/services/ArticlePublisher.php |
| s/modules/wordpress_publishing/publish.php | source/modules/wordpress_publishing/publish.php |
| s/modules/user-management/keyword-bank_generate.php | source/modules/user-management/keyword-bank_generate.php |
| s/modules/wordpress_publishing/index.php | source/modules/wordpress_publishing/index.php |
| s/modules/wordpress_publishing/settings.php | source/modules/wordpress_publishing/settings.php |
| s/modules/knowledge_base/documents.php | source/modules/knowledge_base/documents.php |
| s/modules/knowledge_base/images.php | source/modules/knowledge_base/images.php |
| s/modules/wordpress_publishing/services/TaxonomyAssigner.php | source/modules/wordpress_publishing/services/TaxonomyAssigner.php |
| s/modules/wordpress_publishing/services/ExternalLinkResearch.php | source/modules/wordpress_publishing/services/ExternalLinkResearch.php |
| s/modules/wordpress_credentials/generate_caption.php | source/modules/wordpress_credentials/generate_caption.php |
| s/modules/wordpress_credentials/generate_image.php | source/modules/wordpress_credentials/generate_image.php |

## اسناد Markdown مفقود
این هشت نام در درخت شاخه main با مسیر اعلام‌شده پیدا نشدند؛ نسخه ساختگی ایجاد نشده است:
- s/documents/02-CONTENT-GENERATION-STANDARDS.md
- s/documents/10-CONTENT-OPERATIONS-WORKFLOW.md
- s/documents/11-WORDPRESS-PUBLISHING-PIPELINE.md
- s/documents/15-KNOWLEDGE-BASE-IMAGES-AND-PREPARED-MESSAGES.md
- s/documents/16-AI-MODEL-ROUTING-SCORING-AND-TESTING.md
- s/documents/26-OWNER-DECISIONS-AND-PRODUCT-RULEBOOK.md
- s/documents/27-NEW-MODEL-BLINDSPOTS-AND-CONTEXT.md
- s/CONTENT_GENERATION_STANDARDS.md

## یافته‌های اصلی از کد واقعی

### ۱. تعارض طول عنوان
- operations_api.php، حدود خط ۷۴۶: prompt تولید تیتر وردپرس سقف ۶۰ نویسه را تعیین می‌کند.
- title_rules.php، خط ۷: سقف مشترک ۶۰ و بازه مطلوب ۴۵ تا ۶۰ است.
- TopicPlanner.php، خطوط ۱۵۰ تا ۱۵۲: عنوان بیش از ۵۵ نویسه رد می‌شود.
- ArticlePublisher.php، حدود خط ۵۹۲ و پس از دریافت خروجی: عنوان به ۵۵ نویسه بریده می‌شود.
- این اختلاف فقط در ابزار قدیمی WordPress وجود دارد. Content Studio جدید از مسیر انتشار WordPress استفاده نمی‌کند؛ قرارداد تحویل آن سقف فنی ۳۶۰ نویسه دارد و این سقف، هدف تحریریه‌ای نیست. بنابراین ۵۵ و ۶۰ به‌عنوان محدودیت فعال این ماژول اعمال نمی‌شوند.

### ۲. تفاوت prompt با اعتبارسنجی واقعی
- ArticlePublisher prompt حداقل ۹۰۰ کلمه، H2/H3، جمع‌بندی و سه پرسش FAQ را درخواست می‌کند؛ کد فقط حداقل ۱۵۰۰ نویسه متن را کنترل می‌کند. پس حداقل ۹۰۰ کلمه و سه FAQ الزام فنی اثبات‌شده نیستند.
- همان prompt برای SEO title بازه ۵۰ تا ۷۰ و برای meta description بازه ۱۳۰ تا ۱۶۰ نویسه می‌خواهد؛ اما کد SEO title را در ۷۹ نویسه می‌بُرد و meta description را پس از ۱۴۳ نویسه با بخشی از متن و سه‌نقطه کوتاه می‌کند. این اعداد در Content Studio تا تعیین قرارداد واحد، قانون قطعی نیستند.
- prompt کپشن Instagram تعداد ۵ تا ۸ هشتگ و سقف ۱۸۰۰ نویسه را پیشنهاد می‌کرد، اما کد خروجی بالاتر از ۲۲۰۰ نویسه را کوتاه می‌کرد. این اعداد را به همه شبکه‌ها تعمیم نده.

### ۳. وضعیت فعال‌بودن مسیر قدیمی انتشار
- در publish.php متغیر testMode در حال حاضر true است و تابع publishTest بلافاصله پاسخ می‌دهد. بنابراین مسیر واقعی تولید با AI و فراخوانی TopicPlanner/ArticlePublisher در این endpoint از مسیر عادی اجرا نمی‌شود.
- پرامپت ArticlePublisher و قواعد برنامه‌ریزی، منبع تاریخی و مرجع استخراج‌اند؛ وجود آن‌ها در فایل به معنی فعال‌بودن تولید واقعی در نسخه فعلی ابزار نیست.
- حالت تست، انتشار نمونه و وابستگی‌های آن به Content Studio منتقل نمی‌شوند.

### ۴. قواعد قابل استفاده و منتقل‌شده
- دقت factual و منع جعل ویژگی، مشخصات، قیمت، آمار، گواهی، خبر، URL و ادعاهای برند.
- انتخاب موضوع بر اساس نیاز مخاطب و نیت جست‌وجو؛ جلوگیری از نزدیک‌تکراری‌ها بدون ردکردن اشتراک موضوع عمومی.
- تیتر طبیعی، کامل و خوش‌ساخت؛ تیتر سوشال باید همان وعده و موضوع را منتقل کند.
- کلیدواژه طبیعی، تحقیق قابل راستی‌آزمایی، لینک داخلی فقط به مقصد واقعی همان سایت.
- انتخاب دسته با شناسه واقعی موجود در CMS؛ برچسب در قرارداد فعلی CMS پشتیبانی نمی‌شود؛ کپشن متناسب با پلتفرم؛ تصویر منطبق با محصول و مرجع واقعی.
- یادگیری از بازخورد فقط به‌عنوان ترجیح همان کاربر/نوع خروجی، نه قانون عمومی.

### ۵. مواردی که حذف شدند از استاندارد جدید
نام‌ها و اتصال‌های اختصاصی محصول قبلی، مدل‌های قدیمی، سرویس‌های ثالث، endpointهای API، مسیرهای WordPress REST، نام جدول‌ها و حالت انتشار آزمایشی، جزئیات ابزار قبلی‌اند. این موارد در LEGACY_SOURCE_NOTES.md به‌صورت دسته‌بندی‌شده ثبت شده‌اند و به قواعد یا لینک‌های سایت آکام‌پک منتقل نشده‌اند.

### ۶. دامنه و URL
URLهای جست‌وجوی ابزار قدیمی و مسیرهای API، لینک صفحه عمومی سایت نیستند. در استاندارد جدید، لینک داخلی AkamPack فقط از مقصدهای واقعی و تأییدشده روی دامنه akampack.com انتخاب می‌شود؛ برای سایت دیگر، دامنه از سفارش همان سایت گرفته می‌شود.

## وضعیت
- انتقال ۱۶ فایل PHP: انجام و در نسخه خام نگهداری شده است.
- پاک‌سازی و استخراج قواعد قابل استفاده: انجام اولیه و در اسناد تخصصی همین پوشه ثبت شده است.
- هشت سند Markdown: در شاخه main پیدا نشده‌اند.
- طول تحریریه‌ای عنوان و اعداد هدف SEO برای Content Studio هنوز از سوی مالک تعیین نشده‌اند؛ سقف فنی عنوان ۳۶۰ نویسه است. اختلاف ۵۵/۶۰ فقط سابقه ابزار قدیمی است و تصمیم باز این ماژول محسوب نمی‌شود.
- آزمون اجرای واقعی Content Studio: انجام نشده؛ این تغییر صرفاً مستنداتی است.
