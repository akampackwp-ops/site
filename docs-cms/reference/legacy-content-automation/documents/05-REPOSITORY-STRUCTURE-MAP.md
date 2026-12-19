# مرحله ۱ از ۲۰ — نقشه ساختار و شناسنامه فایل‌های پروژه

> مبنای این نقشه: درخت واقعی مخزن در شاخه main با commit مرجع 130bff777ec3e85c79222fd48097829107c581af. این سند نقش مسیرها را معرفی می‌کند؛ نام فایل به‌تنهایی اثبات‌کننده رفتار اجرایی یا فعال بودن قابلیت نیست. برای هر تغییر باید کد واقعی خوانده شود.

## ۱. هویت و مرزبندی

- مخزن اصلی: lexounwp-eng/s، شاخه main؛ پروژه Kaveh AI.
- برنامه PHP است و کد قابلیت‌ها عمدتاً در modules قرار دارد.
- مسیر محلی شناخته‌شده کاربر: C:\xampp\htdocs\s\ و نشانی http://localhost/s/. دستیار از راه دور به XAMPP، فایل‌های محلی و دیتابیس کاربر دسترسی مستقیم ندارد.
- مخزن akampackwp-ops/site پروژه دیگری است و نباید با این مخزن اشتباه شود.
- پوشه tools/google-flow-extension/ طبق دستور مالک ممنوع‌التغییر است.
- درخت مرجع ۳۰۹ فایل دارد؛ بخش بزرگی از user_uploads داده و رسانه کاربران است، نه کد برنامه.

## ۲. نقشه سطح اول

| مسیر | مسئولیت یا نوع محتوا | نقطه شروع بررسی |
|---|---|---|
| index.php | ورودی اصلی برنامه | bootstrap، احراز هویت، routing |
| login.php، logout.php، register.php | ورود، خروج و ثبت‌نام | همراه app/auth.php و app/security.php |
| profile_update.php | به‌روزرسانی پروفایل | اعتبارسنجی، مالکیت داده و CSRF |
| app/ | هسته مشترک برنامه | قبل از تغییر زیرساختی بررسی شود |
| config/ | پیکربندی DB، ماژول‌ها و GSC | هیچ secret واقعی در مستندات یا commit قرار نگیرد |
| modules/ | ماژول‌ها و endpointهای قابلیت‌ها | UI تا endpoint، سرویس و DB دنبال شود |
| assets/ | CSS، JavaScript و فونت | تغییر ظاهر محدود به فایل‌های مرتبط |
| database/ | schema و مستندات migration | schema.sql کامل و جایگزین schema واقعی نیست |
| storage/ | JSON، cache، log و private storage | امنیت دسترسی HTTP جداگانه تست شود |
| user_uploads/ | رسانه و فایل‌های کاربران/سایت‌ها | داده کاربر؛ حذف یا جابه‌جایی بدون audit ممنوع |
| documents/ | راهنماها و handover | با کد واقعی تطبیق داده شود |
| .github/workflows/ | CI | PHP lint معادل تست runtime نیست |
| CloudflareWorker/ | کد worker مستقل | وجود فایل به معنی فعال بودن provider نیست |
| Mercalli/ | اسکریپت‌های AutoHotkey و تصاویر رابط | ابزار جانبی؛ تغییر فقط با درخواست مشخص |
| TalkingHead-AE2025/ | اسکریپت JSX و راهنمای After Effects | پروژه جانبی تولید ویدئو |
| SOCKS5/ | فایل‌های ابزار/پیکربندی SOCKS5 | قبل از انتشار یا تغییر، حساسیت داده بررسی شود |
| tools/google-flow-extension/ | افزونه Google Flow | طبق دستور مالک مطلقاً تغییر نکند |
| tools/google-flow-extension----------/ | پوشه جدا با نام مشابه | با پوشه ممنوع‌التغییر یکی فرض نشود |
| فایل‌های ریشه ga4-report.php، gsc-oauth.php، gsc-report.php، google-trends.php و backup.php | endpointها/صفحات جانبی | مجوز، نقش، CSRF و اثر عملیات بررسی شود |

## ۳. هسته مشترک app/

| فایل | نقش مورد انتظار | نکته بررسی |
|---|---|---|
| app/bootstrap.php | راه‌اندازی مشترک | ترتیب include، session، DB و تنظیمات |
| app/auth.php | احراز هویت و مجوز | authentication را از authorization جدا نگه دار |
| app/security.php | توابع امنیتی | مصرف‌کنندگان قبل از تغییر بررسی شوند |
| app/database.php | دسترسی یا wrapper دیتابیس | با فایل‌های config اشتباه نشود |
| app/helpers.php | توابع کمکی عمومی | پیش از افزودن helper تکراری جست‌وجو شود |
| app/secret_store.php | نگهداری secretها | secret واقعی log یا مستند نشود |
| app/tenant_settings.php | تنظیمات tenant/site | مرز user و site حفظ شود |
| app/JsonStorage.php | ذخیره‌سازی مرکزی JSON | مسیر، lock، atomic write و migration |
| app/UserDataManager.php | عملیات داده کاربر | پوشش حذف کامل فرض نشود |
| app/KnowledgeProcessingStore.php | ذخیره داده پردازش دانش | مصرف‌کنندگان و فرمت داده trace شوند |
| app/views/header.php، footer.php، not_found.php | قالب مشترک صفحات | تغییر می‌تواند روی تمام ماژول‌ها اثر بگذارد |

## ۴. نقشه ماژول‌ها

شرح زیر بر اساس مسیرها و نام فایل‌هاست و باید هنگام انجام کار با کد تأیید شود.

### داشبورد و مدل‌های AI
- modules/dashboard/index.php: صفحه داشبورد.
- services/AIProviderInterface.php: قرارداد provider.
- AIProviderFactory.php: ساخت provider.
- AIProviderRouter.php: مسیریابی درخواست‌ها.
- AIProviderSettings.php: تنظیمات provider و مدل.
- OpenAIProvider.php: پیاده‌سازی OpenAI.
- test_connection_web.php: مسیر تست اتصال.
- تغییر AI باید مسیر مصرف‌کننده، تنظیمات مرکزی، هزینه، سقف توکن، retry و مدیریت خروجی ناقص را هم بررسی کند. نام نمایشی مدل شناسه API نیست.

### مدیریت کاربر و عملیات محتوا
- modules/user-management/index.php: رابط مدیریت کاربران.
- operations.php و operations_api.php: رابط و endpoint عملیات محتوا.
- operation_toggle.php: تغییر وضعیت عملیات.
- keyword-bank.php، keyword-bank_api.php، keyword-bank_generate.php: رابط، API و تولید بانک کلیدواژه.
- title_rules.php: قواعد مشترک عنوان.
- title_feedback_api.php: بازخورد عنوان.
- seo-history.php: تاریخچه SEO.
- هر تغییر باید نقش، مالکیت user/site، اعتبارسنجی، CSRF و اثر امتیازدهی را بررسی کند.

### تست عنوان
- modules/model-title-test/index.php: رابط تست.
- run.php: اجرای تولید/آزمایش.
- قواعد title_rules.php در user-management نیز باید بررسی شود تا تست و تولید اصلی از هم جدا نشوند.

### پایگاه دانش
- modules/knowledge_base/documents.php و images.php: عملیات اسناد و تصاویر.
- services/KnowledgeDocumentReader.php: خواندن سند.
- همراه app/KnowledgeProcessingStore.php و مسیرهای user_uploads بررسی شود.

### کتابخانه سبک تصویر و پیام آماده
- modules/image-style-library/index.php و image.php: رابط و ارائه تصویر سبک.
- modules/prepared-messages/index.php، image.php و preference.php: پیام آماده، تصویر و ترجیح‌ها.
- سیاست مالک درباره عدم استفاده از تصاویر کتابخانه مدیریت به‌عنوان reference رعایت شود؛ منبع واقعی تصویر را از کد بررسی کن.

### SEO
- modules/seo-check/index.php: رابط.
- analyze.php: endpoint تحلیل.
- save-rendered.php: ذخیره خروجی renderشده.
- AI-ANALYSIS-GUIDE.md: راهنمای داخلی ماژول.
- سند مرجع سیاست خروجی documents/03-SEO-ANALYSIS-GUIDE.md است؛ اختلاف promptها قبل از تغییر بررسی شود.

### انتشار WordPress
- modules/wordpress/config.php: تنظیمات/اتصال WordPress.
- modules/wordpress_publishing/index.php: رابط انتشار.
- settings.php: تنظیمات انتشار.
- publish.php: endpoint مقاله.
- publish_messengers.php: endpoint پیام‌رسان‌ها.
- assets/js/wordpress_publishing.js: رفتار سمت مرورگر.
- services/ArticlePublisher.php، TopicPlanner.php، TaxonomyAssigner.php، TaxonomyPreviewStore.php و ExternalLinkResearch.php: سرویس‌های انتشار و موضوع/طبقه‌بندی/لینک.
- هشدار ممیزی: ArticlePublisher مقدار status=publish می‌فرستد؛ تست فقط روی staging و با تأیید مالک.

### شبکه‌های اجتماعی
- modules/instagram_connect/index.php، generate_caption.php، generate_image.php و publish_linked.php: رابط و مسیرهای کپشن، تصویر و انتشار.
- modules/wordpress_credentials/generate_caption.php و generate_image.php مسیرهای جداگانه‌اند؛ با مسیرهای instagram اشتباه نشوند.
- قبل از تغییر انتشار، مجوز OAuth، حساب متصل و اثر واقعی عملیات بررسی شود.

### صف کارها
- modules/jobs/index.php: رابط.
- schema.sql: schema صف.
- services/JobQueue.php: مدیریت صف.
- services/JobWorker.php و worker.php: اجرای job.
- run_worker.bat: اجرای worker در Windows.
- assets/css/jobs.css و assets/js/jobs.js: رابط.
- README ماژول را بخوان؛ worker ممکن است عملیات واقعی اجرا کند، پس بدون شناخت job آن را اجرا نکن.

### سایر ماژول‌ها
- modules/feedback/: index.php، submit.php، poll.php، mark-read.php و delete.php؛ گردش بازخورد/اعلان.
- modules/opportunity_discovery/index.php و README: کشف فرصت؛ فعال بودن قابلیت را فقط با بررسی کد تأیید کن.

## ۵. پیکربندی، داده و ظاهر

- config/database.php و config/database_connection.php: پیکربندی اتصال DB؛ با app/database.php یکی نیستند.
- config/modules.php: فهرست یا تنظیم ماژول‌ها؛ routing واقعی نیز باید بررسی شود.
- config/google-search-console.php: تنظیمات GSC؛ token و secret را در گزارش نیاور.
- database/schema.sql در ممیزی قبلی ناقص/placeholder تشخیص داده شده؛ schema واقعی باید از DB آزمایشی استخراج شود.
- database/migrations/README.md وضعیت migrationها را توضیح می‌دهد؛ وجود پوشه به معنی وجود migration نسخه‌بندی‌شده نیست.
- storage/.htaccess، storage/json/.htaccess و storage/private/.htaccess محافظت مسیرها را هدف می‌گیرند؛ امنیت واقعی با درخواست HTTP آزمایش شود.
- storage/cache/ و storage/logs/ محل داده runtime هستند؛ اطلاعات حساس نباید وارد log شوند.
- assets/css/app.css و app-dark.css stylesheetهای اصلی‌اند.
- assets/js/app.js و fa-localize.js فایل‌های JavaScript عمومی‌اند.
- فونت‌های Vazirmatn در assets/fonts/webfonts/ قرار دارند؛ طبق خواسته مالک از فونت خارجی استفاده نکن.

## ۶. user_uploads و مالکیت داده

- user_uploads شامل پوشه‌های user، سایت و دسته‌هایی مانند company_images، knowledge_images، brand_logo و operations است.
- وجود مسیرهای user_N/sites/<site-key>/ نشان می‌دهد رسانه ممکن است در سطح user یا site نگهداری شود؛ فرض یک پوشه واحد برای همه داده‌ها نادرست است.
- manifest.json و فایل‌های lock ممکن است در مدیریت رسانه و هم‌زمانی نقش داشته باشند؛ حذف یا بازسازی آن‌ها بدون شناخت پروتکل ممنوع.
- فایل‌های رسانه موجود در GitHub داده‌اند؛ برای تمیزکاری خودسرانه حذف نشوند.
- حذف کاربر نیازمند ماتریس مالکیت جدول‌ها، روابط site/content، manifestها، مسیرهای legacy و فایل‌های خارج از پوشه کاربر است. صرف جست‌وجوی user_id کافی نیست.

## ۷. ابزارهای جانبی

- Mercalli/: چند نسخه Mercalli_Batch_Analyze_v*.ahk و تصاویر مرجع دارد؛ نسخه با شماره بالاتر را بدون مقایسه نهایی فرض نکن.
- TalkingHead-AE2025/: اسکریپت JSX، README و adress.txt؛ فایل آدرس را حساس بررسی کن.
- CloudflareWorker/worker.js: وجود پیاده‌سازی اثبات‌کننده فعال بودن Cloudflare در برنامه نیست.
- SOCKS5/: محتوای فایل‌ها را قبل از انتشار از نظر اطلاعات اتصال بررسی کن.
- دو پوشه افزونه Google Flow نام مشابه دارند؛ tools/google-flow-extension/ صریحاً ممنوع‌التغییر است و با پوشه دیگر جایگزین نشود.

## ۸. روش استفاده از نقشه در هر تغییر

1. مسیر صفحه یا ماژول را پیدا کن.
2. UI را بخوان و actionها، فرم‌ها و درخواست‌های JS را استخراج کن.
3. endpointهای مقصد را پیدا کن و احراز هویت، نقش، CSRF، اعتبارسنجی و ownership را بررسی کن.
4. سرویس‌ها و کلاس‌های مشترک را trace کن؛ منطق تکراری نساز.
5. محل ذخیره را مشخص کن: DB، JSON مرکزی، storage یا user_uploads.
6. مصرف‌کنندگان دیگر همان سرویس/جدول را پیدا کن تا regression ایجاد نشود.
7. تست مناسب را تعیین کن و syntax، تست رفتاری، staging و تست دستی را از هم جدا نگه دار.
8. READMEها و نقشه را در صورت تغییر معماری به‌روزرسانی کن.

## ۹. مرزهای این مرحله

این سند هنوز call graph خط‌به‌خط همه ۳۰۹ فایل نیست. نام فایل اثبات نمی‌کند endpoint در UI فعال است یا ماژول در production استفاده می‌شود. schema واقعی DB، داده runtime، secretها و رفتار سرویس خارجی از درخت GitHub کامل دیده نمی‌شود. تست‌های XAMPP، OAuth، انتشار staging و حذف کاربر همچنان تابع سند 04 هستند. مراحل بعدی از ۲۰ مرحله باید جریان اجرا، وابستگی‌ها و قوانین اجرایی را با خواندن کد واقعی تکمیل کنند؛ مرحله اول فقط نقشه و شناسنامه مخزن است.
