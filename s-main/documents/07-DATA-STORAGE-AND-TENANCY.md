# مرحله ۳ از ۲۰ — معماری داده، ذخیره‌سازی JSON، تنظیمات رمزنگاری‌شده و مالکیت کاربر

> این سند رفتار فایل‌های مرکزی ذخیره‌سازی را بر اساس کد شاخه main توضیح می‌دهد. هدف، شناخت مرزهای داده و جلوگیری از حذف/انتقال اشتباه است. این مرحله هیچ داده‌ای را تغییر نداده و هیچ مهاجرت یا تست runtime اجرا نکرده است.

## ۱. مدل ذخیره‌سازی چندلایه

داده‌های برنامه فقط در یک محل نیستند. هنگام بررسی هر قابلیت، این چهار دسته را از هم جدا کن:

1. **داده رابطه‌ای در MySQL/MariaDB:** کاربران، پروفایل شرکت، تنظیمات غیرحساس، تاریخچه پردازش، صف کارها و داده‌های عملیاتی.
2. **JSON خصوصی مرکزی:** فایل‌های متعلق به هر کاربر در `storage/json/user_<id>/` و داده‌های سراسری در `storage/json/global/`.
3. **فایل‌های خصوصی legacy و تنظیمات رمزنگاری‌شده:** مسیرهای قدیمی مانند `storage/private/user_<id>/` که بخشی از داده‌ها از آن‌ها به JSON مرکزی منتقل می‌شود؛ کلید رمزنگاری نیز در مسیر خصوصی کاربر قرار دارد.
4. **فایل‌های آپلود و رسانه:** `user_uploads/user_<id>/` و ساختارهای site-scoped مانند `sites/<site-key>/`؛ فایل رسانه و metadata آن ممکن است در دو محل متفاوت باشد.

هیچ‌کدام از این دسته‌ها را صرفاً بر اساس نام فایل، منبع یگانه یا کامل داده فرض نکن. یک قابلیت ممکن است هم‌زمان از DB، JSON و رسانه استفاده کند.

## ۲. اتصال دیتابیس

### `app/database.php`
- کلاس `Database::connect(array $config)` یک PDO با DSN نوع MySQL می‌سازد.
- charset از config خوانده می‌شود و مقدار پیش‌فرض utf8mb4 است.
- PDO روی exception mode و associative fetch تنظیم شده و emulate prepares خاموش است.
- تابع در صورت شکست اتصال exception می‌دهد؛ مدیریت خطا در bootstrap انجام می‌شود.

### `config/database.php`
- فایل فعلی مقادیر پیش‌فرض توسعه محلی را برمی‌گرداند: host، port، database، username، password و charset.
- مقادیر این فایل در محیط‌های مختلف ممکن است متفاوت باشند؛ هیچ‌وقت credential واقعی را در مستندات، issue یا log کپی نکن.
- تغییر ساختار config باید با `app/bootstrap.php` و تمام محیط‌های اجرا تطبیق داده شود.
- فایل config موجود در مخزن را معادل تنظیمات سرور production فرض نکن.

## ۳. معماری JsonStorage

فایل: `app/JsonStorage.php`

کلاس `JsonStorage` مسئول ساخت و resolve مسیرهای JSON است؛ این کلاس API عمومی read/write محتوای JSON ارائه نمی‌کند، بلکه مسیر امن را برمی‌گرداند و مهاجرت legacy شناخته‌شده را انجام می‌دهد.

### ریشه‌ها
- داده اختصاصی کاربر: `storage/json/user_<userId>/`
- داده سراسری: `storage/json/global/`
- wrapperهای سازگاری:
  - `app_user_json_dir($userId)`
  - `app_user_json_path($userId, $relativePath, $createDirectory)`
  - `app_global_json_path($relativePath, $createDirectory)`
  - `app_json_path_from_legacy($legacyPath, $expectedUserId)`

### اعتبارسنجی مسیر
- شناسه کاربر باید بزرگ‌تر از صفر باشد.
- مسیر نسبی نباید خالی، absolute، دارای drive prefix، یا شامل بخش‌های خالی، `.`، `..` و null byte باشد.
- پسوند فقط JSON پذیرفته می‌شود.
- پوشه storage، ریشه JSON، پوشه‌های میانی و فایل مقصد از نظر symlink بررسی می‌شوند.
- پس از ساخت مسیر، realpath والد با ریشه مجاز مقایسه می‌شود تا خروج از محدوده جلوگیری شود.
- پوشه‌ها با permission محدود 0700 و فایل محافظ با 0600 ساخته/تنظیم می‌شوند؛ نتیجه نهایی permission باید روی سیستم‌عامل/هاست واقعی تست شود.

### محافظت وب
- هنگام ایجاد پوشه مرکزی، `.htaccess` با deny و `index.html` خالی ساخته می‌شود.
- وجود این فایل‌ها به‌تنهایی اثبات نمی‌کند که همه سرورها دسترسی HTTP را مسدود کرده‌اند؛ Apache، Nginx، DirectAdmin و تنظیمات document root ممکن است رفتار متفاوت داشته باشند.
- تست درخواست مستقیم HTTP به فایل آزمایشی در محیط staging لازم است. فایل واقعی حساس را برای تست عمومی نساز.

## ۴. مهاجرت از مسیرهای قدیمی JSON

تابع: `JsonStorage::fromLegacy($legacyPath, $expectedUserId)`

مسیرهای legacy شناخته‌شده در کد:
- `user_uploads/user_<id>/<relative>.json` ← `user_<id>/uploads/<relative>.json`
- `storage/private/user_<id>/<relative>.json` ← `user_<id>/settings/<relative>.json`
- `storage/knowledge/user_<id>/<relative>.json` ← `user_<id>/knowledge-processing/<relative>.json`
- `storage/knowledge-images/user_<id>/<relative>.json` ← `user_<id>/knowledge-images/<relative>.json`
- `storage/private/chirpie-settings.json` ← global/legacy/chirpie-settings.json
- `storage/private/system-secrets.json` ← global/system-secrets.json
- `storage/private/image-style-library/<file>.json` و `text-knowledge/<file>.json` ← مسیر متناظر در global

رفتار مهاجرت:
1. مسیر منبع باید زیر APP_ROOT باشد و symlink نباشد.
2. مسیر به یکی از الگوهای allowlist شده تطبیق داده می‌شود؛ مسیر ناشناخته رد می‌شود.
3. مالک استخراج‌شده از مسیر با expectedUserId مقایسه می‌شود.
4. برای مقصد lock اختصاصی گرفته می‌شود.
5. اگر مقصد وجود داشته باشد، SHA-256 دو نسخه مقایسه می‌شود؛ در صورت تفاوت مهاجرت متوقف می‌شود و هیچ نسخه‌ای overwrite نمی‌شود.
6. JSON منبع parse می‌شود؛ JSON خراب دست‌نخورده باقی می‌ماند.
7. ابتدا فایل موقت نوشته، hash بررسی و سپس با rename به مقصد منتقل می‌شود.
8. پس از انتقال موفق، فایل legacy حذف می‌شود؛ اگر حذف شکست بخورد، هشدار در log ثبت می‌شود.

**هشدار عملیاتی:** فراخوانی این تابع ممکن است فایل legacy را حذف کند. آن را یک تابع صرفاً خواندنی فرض نکن. پیش از اجرای هر مسیر migration، backup و dry-run/بررسی hash لازم است.

## ۵. تنظیمات tenant و اسرار اتصال

فایل: `app/tenant_settings.php`

این فایل تنظیمات را بر اساس userId تفکیک می‌کند. در کد فعلی دو نوع storage وجود دارد:

### الف) تنظیمات اتصال حساس
تابع `tenant_connection_setting_key($key)` کلیدهایی از جمله این موارد را حساس می‌شناسد:
- WordPress: `wp_site_url`, `wp_username`, `wp_application_password`
- Instagram: `instagram_account_id`, `instagram_username`
- Chirpie: `chirpie_api_key`
- Google Search Console: `gsc_property`, `gsc_property_type`, `gsc_google_email`, `gsc_access_token`, `gsc_refresh_token`, `gsc_token_expires_at`, `gsc_connected`, `gsc_connected_at`
- تنظیمات پیام‌رسان‌ها با کلیدهای `messenger_<platform>`

این داده‌ها در فایل `storage/json/user_<id>/settings/connection-settings.json` نگهداری می‌شوند؛ payload با AES-256-GCM رمزنگاری می‌شود.

### ب) تنظیمات عمومی‌تر
کلیدهایی که در allowlist حساس نیستند، در جدول `user_app_settings` ذخیره می‌شوند:
- کلید اصلی ترکیبی `(user_id, setting_key)`
- مقدار در `setting_value`
- جدول در صورت نیاز با `tenant_settings_ensure_schema()` ساخته می‌شود.
- FK به users با ON DELETE CASCADE تعریف شده است.

### رمزنگاری
- کلید ۳۲ بایتی مستقل برای هر کاربر در `storage/private/user_<id>/.encryption-key` ساخته می‌شود.
- فایل کلید با permission محدود ایجاد می‌شود؛ پوشه خصوصی نیز .htaccess deny دریافت می‌کند.
- برای هر write، IV تصادفی ۱۲ بایتی تولید و AES-256-GCM با authentication tag استفاده می‌شود.
- فایل شامل cipher، iv، tag و ciphertext کدشده Base64 است.
- فایل plaintext تنظیمات اتصال در storage مرکزی وجود ندارد؛ محتوای JSON مرکزی، envelope رمزنگاری‌شده است.
- اگر کلید رمزنگاری گم شود یا با فایل رمزنگاری‌شده جفت نباشد، رمزگشایی ممکن نیست. backup باید فایل تنظیمات رمزنگاری‌شده و کلید همان کاربر را با هم حفظ کند.

### نوشتن امن
- payload ابتدا در فایل موقت انحصاری نوشته می‌شود.
- lock، fflush و permission محدود اعمال می‌شود.
- سپس rename فایل موقت جایگزین فایل مقصد می‌شود.
- در شکست نوشتن، فایل موقت پاک و نسخه قبلی حفظ می‌شود.

## ۶. مهاجرت تنظیمات legacy

تابع `tenant_settings_migrate_legacy($pdo, $userId)`:
- داده‌های allowlist مشخصی را از جدول قدیمی `user_app_settings` می‌خواند.
- فقط کلیدهایی که در فهرست مجازند و در فایل رمزنگاری‌شده از قبل وجود ندارند، به فایل منتقل می‌شوند.
- ابتدا فایل رمزنگاری‌شده نوشته می‌شود؛ سپس ردیف‌های legacy حذف می‌شوند.
- برای هر userId در همان درخواست با static cache از تکرار جلوگیری می‌کند.
- در صورت خطا cache پاک می‌شود و خطا ثبت/دوباره پرتاب می‌شود.

نکته بررسی: allowlist مهاجرت legacy و allowlist کلیدهای حساس دقیقاً یکسان نیستند؛ هنگام افزودن کلید جدید هر دو محل و منبع legacy را بررسی کن.

## ۷. تنظیمات پیام‌رسان‌ها

- پلتفرم‌های پذیرفته‌شده در توابع این فایل: telegram، bale، rubika و eitaa.
- `tenant_messenger_settings_migrate()` فایل legacy پیام‌رسان را به تنظیمات مشترک رمزنگاری‌شده منتقل می‌کند.
- هر رکورد قدیمی با AES-256-GCM و کلید مختص کاربر رمزگشایی می‌شود.
- پس از نوشتن موفق تنظیمات مشترک، marker با نام `.messenger-migrated` ساخته و فایل مرکزی legacy حذف می‌شود.
- `tenant_messenger_get_all()` مقادیر هر چهار پلتفرم را decode می‌کند.
- `tenant_messenger_set()` فقط پلتفرم‌های allowlist را می‌پذیرد.

این مسیر نیز migration و حذف فایل دارد؛ اجرای آن روی داده واقعی باید با backup و تست staging انجام شود.

## ۸. هویت پایدار سایت و مرز user/site

تابع‌های اصلی:
- `tenant_site_key($pdo, $userId, $siteUrl)`
- `tenant_site_key_migrate_legacy_paths($userId, $siteUrl, $siteKey)`

### جدول هویت
- جدول `user_site_identity` در زمان اجرا ساخته می‌شود.
- هر user یک site_key پایدار ۶۴ کاراکتری دارد؛ کلید اصلی جدول user_id است.
- current_url آخرین URL ثبت‌شده است.
- site_key با تغییر URL عوض نمی‌شود؛ این رفتار برای حفظ هویت داده و مسیرهای قبلی است.
- جدول در تعریف فعلی FK صریح به users ندارد؛ بنابراین حذف کاربر را نباید فقط به cascade این جدول واگذار کرد.

### ساخت/adopt کلید
- کلید اولیه بر پایه SHA-256 URL نرمال‌شده ساخته می‌شود.
- اگر قبلاً کلید معتبر برای user وجود داشته باشد، همان حفظ و current_url به‌روز می‌شود.
- در مهاجرت legacy، کد تلاش می‌کند کلید یکتای موجود را از wp_publishing_settings یا مسیرهای اسناد سایت adopt کند.
- اگر چند کلید کاندید وجود داشته باشد، انتخاب دلخواه انجام نمی‌دهد؛ منطق fallback را دقیقاً از کد بخوان.
- کلید site برای تفکیک داده‌های سایت در یک user استفاده می‌شود؛ userId و siteKey دو شناسه با نقش متفاوت‌اند.

### انتقال مسیرهای legacy
کد تلاش می‌کند پوشه‌ها و manifestهای قدیمی را به ساختار site-scoped منتقل یا در JSON مرکزی ثبت کند؛ از جمله:
- knowledge_images
- company_images
- knowledge_documents
- storage/knowledge
- storage/knowledge-images

در این فرایند ممکن است فایل‌ها copy یا rename شوند و manifestها merge شوند. به همین علت اجرای `tenant_site_key()` می‌تواند side effect مهاجرت داشته باشد؛ تابع را صرفاً getter بدون اثر جانبی فرض نکن.

## ۹. KnowledgeProcessingStore: تاریخچه و cache پردازش

فایل: `app/KnowledgeProcessingStore.php`

این کلاس cache نسخه‌دار پردازش را به صورت tenant-scoped نگه می‌دارد.

### جداول runtime
`knowledge_processing_history`:
- user_id، site_key، process_key
- source_hash، source_version، processor_version
- model_name، status، source_meta، result_json، error_message
- lease_until، created_at، completed_at
- unique key روی user_id + site_key + process_key + source_hash + processor_version

`knowledge_processing_locks`:
- یک ردیف برای هر user/site/process
- برای serialize کردن اجرای یک lane پردازش

هر دو جدول با `ensureSchema()` در زمان اجرا ساخته می‌شوند. schema.sql ریشه را جایگزین schema واقعی این جداول ندان.

### fingerprint
- داده ورودی آرایه‌ای به‌صورت بازگشتی normalize می‌شود.
- کلیدهای associative sort می‌شوند تا ترتیب کلیدها hash را بی‌دلیل تغییر ندهد.
- JSON canonical شده با SHA-256 fingerprint می‌شود.
- تغییر محتوا یا processor_version باعث stale شدن نتیجه می‌شود.

### چرخه پردازش
- `needsProcessing()`: آخرین history همان user/site/process را بررسی می‌کند؛ دلیل stale می‌تواند never_processed، source_changed، processor_changed یا incomplete_processing باشد.
- `begin()`: ورودی را fingerprint می‌کند، transaction باز می‌کند، lane lock می‌گیرد و نتیجه completed یکسان را cache hit می‌کند.
- اگر همان ورودی در حال پردازش و lease معتبر باشد busy برمی‌گرداند.
- اگر lane دیگری در همان user/site/process فعال باشد busy می‌دهد.
- lease پیش‌فرض ۱۰ دقیقه است.
- retry یک run قدیمی، source_version را افزایش می‌دهد تا worker قدیمی نتواند نتیجه منسوخ را ثبت کند.
- `complete()`: فقط اگر runId، sourceVersion، status و lease هنوز معتبر باشند نتیجه را completed می‌کند.
- `fail()`: run متناظر را failed می‌کند و متن خطا را تا ۴۰۰۰ نویسه محدود می‌کند.
- `history()`: تاریخچه همان tenant/process را با limit بین ۱ تا ۱۰۰ برمی‌گرداند.

### قاعده استفاده
- process_key باید نام stage مشخص باشد؛ stageهای مستقل باید کلید جدا داشته باشند.
- هر ورودی مؤثر در خروجی باید در source fingerprint حضور داشته باشد.
- تغییر prompt، منطق پردازش یا schema نتیجه باید processor_version را بازبینی کند.
- statusهای processing/completed/failed/busy/cached معانی متفاوت دارند؛ busy به معنی خطای قطعی نیست.
- هیچ نتیجه‌ای را صرفاً با وجود row در history معتبر فرض نکن؛ status، hash، processor_version و lease را بررسی کن.

## ۱۰. حذف کاربر: آنچه کد انجام می‌دهد و آنچه تضمین نمی‌کند

فایل: `app/UserDataManager.php`

### رفتار موجود
- فقط کاربران با role برابر user از جدول users انتخاب می‌شوند؛ admin حذف نمی‌شود.
- جدول‌های دیتابیس با ستون user_id و نیز ستون‌هایی که FK مستقیم به users دارند از information_schema کشف می‌شوند.
- برای جدول‌های کشف‌شده ترتیب حذف بر اساس روابط FK محاسبه می‌شود.
- ردیف‌هایی که هر یک از ستون‌های شناسایی‌شده‌شان برابر userId باشد حذف می‌شوند.
- عملیات DB در transaction انجام می‌شود؛ در خطا rollback می‌شود.
- پس از commit دیتابیس، چند مسیر فایل شناخته‌شده برای همان user حذف می‌شوند:
  - storage/private/user_<id>
  - storage/json/user_<id>
  - user_uploads/user_<id>
  - storage/knowledge-images/user_<id>
  - storage/knowledge/user_<id>
- snapshotهای legacy مشخص‌شده در user-deletion-backups نیز حذف می‌شوند.
- هشدارهای پاک‌سازی فایل در خروجی file_cleanup_warnings گزارش می‌شوند.

### محدودیت‌ها و خطرهای مهم
- پوشه‌های runtime که فقط با site_key یا content_id مرتبط‌اند و user_id ندارند ممکن است کشف نشوند.
- جدول user_site_identity در کد فعلی FK به users ندارد و ستون site_key آن می‌تواند در جدول‌ها/فایل‌های دیگر استفاده شود.
- فایل‌های خارج از مسیرهای allowlist حذف نمی‌شوند.
- حذف فایل بعد از commit دیتابیس انجام می‌شود؛ اگر پاک‌سازی فایل شکست بخورد، rollback دیتابیس دیگر ممکن نیست و هشدار برمی‌گردد.
- تابع backup تولید نمی‌کند؛ خروجی backups خالی است. حذف دائمی است.
- تابع به تنهایی اثبات‌کننده حذف همه آثار یک user نیست.

**ممنوع:** اجرای deleteCustomers روی حساب واقعی یا staging دارای داده واقعی بدون تأیید مالک، backup مستقل DB و فایل‌ها، inventory مالکیت و dry-run گزارش‌شده.

## ۱۱. جدول خلاصه مالکیت

| نوع داده | شناسه/محدوده مالکیت | محل اصلی شناخته‌شده | نکته |
|---|---|---|---|
| حساب و نقش | userId | users | role و status مجزا هستند |
| نام شرکت | userId | business_profiles.company_name | header ممکن است آن را نمایش دهد |
| تنظیمات عادی | userId + setting_key | user_app_settings | جدول در زمان اجرا ساخته می‌شود |
| secretهای اتصال | userId | JSON مرکزی رمزنگاری‌شده | کلید جداگانه در storage/private |
| JSON اختصاصی | userId + relative path | storage/json/user_<id> | فقط مسیر، نه API کامل JSON |
| JSON سراسری | system scope | storage/json/global | باید جدا از داده tenant نگهداری شود |
| رسانه | userId و گاهی siteKey | user_uploads/... | manifest ممکن است در JSON مرکزی باشد |
| پردازش دانش | userId + siteKey + processKey | knowledge_processing_history | cache نسخه‌دار و tenant-scoped |
| هویت سایت | userId → siteKey | user_site_identity | siteKey پایدار می‌ماند |
| داده‌های job | وابسته به schema و payload هر job | modules/jobs | در مرحله اختصاصی صف بررسی می‌شود |

## ۱۲. چک‌لیست اجباری قبل از تغییر storage یا داده

1. مالک داده را مشخص کن: user، site، global یا system.
2. تمام مصرف‌کنندگان مسیر/کلید را در مخزن جست‌وجو کن.
3. تشخیص بده تابع موردنظر getter ساده است یا migration/حذف/copy/rename هم انجام می‌دهد.
4. schema واقعی DB و FKها را از محیط آزمایشی بگیر؛ schema.sql ناقص را مبنا قرار نده.
5. قبل از migration، backup و hash منبع/مقصد ثبت کن.
6. در صورت وجود دو نسخه متفاوت، توقف کن؛ overwrite خودکار ممنوع.
7. تست را با user آزمایشی و site آزمایشی مجزا انجام بده.
8. دسترسی مستقیم HTTP به فایل حساس را از بیرون web root/مرز امنیتی آزمایش کن.
9. پس از تست، تعداد ردیف‌ها، فایل‌ها و hashها را مقایسه کن.
10. نتیجه را با ذکر commit و محیط واقعی در همین مجموعه مستندات ثبت کن.

## ۱۳. مواردی که هنوز نیازمند بررسی عملی یا مراحل بعدی‌اند

- تست runtime مسیرهای symlink، traversal، permission و lock روی Windows/XAMPP و هاست Linux.
- تست هم‌زمانی نوشتن JSON و migration در دو درخواست.
- استخراج schema واقعی DB و inventory کامل ارتباط‌های site_key/content_id.
- اثبات اینکه تمام فایل‌های حساس از طریق وب غیرقابل دسترسی‌اند.
- بررسی همه محل‌های فراخوانی tenant_site_key و اثر side effect آن‌ها.
- dry-run حذف مشتری آزمایشی و تطبیق inventory قبل/بعد.
- تست بازیابی تنظیمات رمزنگاری‌شده با backup جفت‌شده فایل و کلید.


### محافظت از پوشه JSON مرکزی

در `app/JsonStorage.php` فایل‌های `.htaccess` و `index.html` در ریشه JSON در صورت symlink بودن رد می‌شوند. فایل deny با ایجاد انحصاری ساخته می‌شود و محتوای موجود نیز باید هر دو قانون `Require all denied` و `Deny from all` را داشته باشد؛ در صورت عدم تأیید، ذخیره‌سازی fail-closed متوقف می‌شود. تست ایستای regression این کنترل‌ها را بررسی می‌کند. این محافظت برای Apache است؛ در Nginx باید deny معادل در پیکربندی سرور اعمال شود.


### اعتبارسنجی فایل قفل مهاجرت JSON

قفل مهاجرت در `JsonStorage::fromLegacy()` پیش و پس از بازکردن از نظر symlink بررسی می‌شود؛ سپس نوع فایل و شناسه‌های device/inode مسیر با handle بازشده مقایسه می‌شوند. فقط پس از تطبیق، `flock(LOCK_EX)` اجرا می‌شود. این کار از دنبال‌کردن فایل قفل پیوندشده یا تعویض‌شده و قفل‌کردن ناخواسته فایل دیگری جلوگیری می‌کند.


دایرکتوری مرکزی `storage/json` نیز هنگام آماده‌سازی مسیر به مجوز `0700` محدود می‌شود؛ علاوه بر آن، پوشه اختصاصی کاربر یا global نیز با همین سطح دسترسی تنظیم می‌شود.


پیش از حذف فایل JSON قدیمی پس از انتقال یا تشخیص نسخه تکراری، hash منبع دوباره محاسبه و با hash تأییدشده مقایسه می‌شود. اگر فایل در فاصله انتقال تغییر کرده یا به symlink تبدیل شده باشد، نسخه قدیمی حذف نمی‌شود و هشدار در log ثبت می‌شود تا هر دو نسخه برای بررسی باقی بمانند.


### بررسی مسیرهای legacy هنگام انتقال JSON

پیش از دسته‌بندی یا انتقال فایل قدیمی، تمام اجزای مسیر نسبی از ریشه برنامه تا خود فایل بررسی می‌شوند؛ وجود symlink در هر جزء باعث توقف انتقال می‌شود. این کنترل علاوه بر بررسی realpath و symlink خود فایل است و مانع می‌شود مسیر ظاهری یک کاربر از طریق پوشه پیوندی به فایل کاربر دیگر اشاره کند.


بررسی symlink روی مسیر ورودیِ اصلی پیش از اجرای `realpath()` انجام می‌شود؛ بنابراین canonicalization نمی‌تواند شواهد symlink بودن یکی از پوشه‌های والد را پنهان کند. بررسی مسیر canonical نیز پس از آن حفظ شده است.


### ذخیره‌سازی کلیدهای سیستمی

فایل‌های deny و index در پوشه خصوصی به‌صورت exclusive ساخته و سپس وجود، نوع و قوانین deny بررسی می‌شوند. فایل قفل کلید رمزنگاری با تطبیق device/inode قبل و بعد از قفل‌گذاری اعتبارسنجی می‌شود؛ کلید فقط از فایل عادی ۴۴ بایتی خوانده می‌شود. فایل envelope رمزنگاری‌شده نیز symlink یا فایل غیرعادی را رد می‌کند و خواندن آن به ۱ مگابایت محدود است.


نوشتن envelope رمزنگاری‌شده نیز از فایل موقت تصادفی ۱۲۸ بیتی با ایجاد exclusive، مجوز 0600، نوشتن کامل و flush، بررسی اندازه و SHA-256 استفاده می‌کند و فقط پس از تأیید با rename اتمیک جایگزین می‌شود.


### تنظیمات رمزنگاری‌شده هر tenant

خواندن envelope تنظیمات اتصال به فایل عادی غیر symlink و سقف ۱ مگابایت محدود شده و تطبیق device/inode قبل و بعد از خواندن انجام می‌شود. کلید رمزنگاری فقط از فایل عادی ۴۴ بایتی خوانده می‌شود. نوشتن تنظیمات از فایل موقت exclusive با نام تصادفی ۱۲۸ بیتی، مجوز 0600، بررسی اندازه و SHA-256 و سپس rename اتمیک استفاده می‌کند.


### کش حساب‌های Instagram برای هر tenant

فهرست حساب‌های Chirpie حداکثر ۱ مگابایت خوانده می‌شود و فایل symlink یا فایل غیرعادی رد می‌شود؛ تطبیق device/inode قبل و بعد از خواندن انجام می‌شود. نوشتن کش با قفل جداگانه، فایل موقت exclusive تصادفی ۱۲۸ بیتی، مجوز 0600، بررسی SHA-256 و rename اتمیک انجام می‌شود. حداکثر ۱۰۰ حساب در کش نگهداری می‌شود.


## الزام مالک: یک ریشه واحد برای JSONهای داده‌ای

تصمیم قطعی مالک این است که JSONهای داده‌ای پراکنده نباشند و زیر `storage/json/` تجمیع شوند:

- `storage/json/user_{id}/` برای تمام JSONهای اختصاصی هر کاربر.
- `storage/json/global/` برای JSONهای سراسری سیستم.
- دسترسی و نوشتن از مسیر `app/JsonStorage.php` انجام شود؛ فایل JSON جدید در کنار PHP یا در پوشه‌های پراکنده ایجاد نشود.

### وضعیت و محدودیت فعلی

کلاس `app/JsonStorage.php` و مسیرهای `userDirectory()`، `userPath()`، `globalPath()` و `fromLegacy()` وجود دارند. مهاجرت legacy با اعتبارسنجی محتوا و hash انجام می‌شود، اما نسخه قدیمی را خودکار حذف نمی‌کند. این تصمیم امنیتی است و به معنی مهاجرت کامل نیست.

در آخرین tree، نمونه‌هایی از فایل‌های JSON قدیمی/manifest هنوز در `user_uploads/user_{id}/` و `storage/knowledge/user_{id}/` وجود دارند. قبل از جابه‌جایی یا حذف باید مشخص شود کدام JSON داده runtime است، کدام manifest بخشی از سیستم آپلود است و کدام فایل ثابت/سیستمی است. پوشه‌های یادشده ممکن است تصاویر و داده غیر JSON هم داشته باشند.

### چک‌لیست تکمیل مهاجرت

- [ ] inventory کامل JSONهای داده‌ای در کل مخزن و مسیرهای runtime.
- [ ] تعیین مالکیت هر فایل: user، site، global یا system.
- [ ] انتقال تمام reader/writerها به JsonStorage.
- [ ] backup و dry-run؛ ثبت تعداد و SHA-256 فایل‌های مبدأ و مقصد.
- [ ] بررسی اختلاف‌ها و توقف در صورت وجود نسخه‌های متفاوت.
- [ ] حذف legacy فقط در maintenance کنترل‌شده، پس از اثبات یکسانی و نبود مصرف‌کننده.
- [ ] تست tenant isolation و اثبات عدم حذف داده کاربران دیگر.
- [ ] تست حذف کاربر و گزارش دقیق فایل‌های باقی‌مانده.

تا بسته‌شدن تمام موارد بالا، «JSON مرکزی» فقط زیرساخت و مقصد استاندارد است و نباید ادعا شود همه JSONهای داده‌ای به آن منتقل شده‌اند.


## ممیزی تکمیلی فایل‌های runtime که هنوز در Git ردیابی می‌شوند

درخت کامل `main` بررسی شد؛ این بررسی فقط وضعیت repository را نشان می‌دهد و به filesystem هاست یا نسخه محلی دسترسی ندارد.

- با وجود قواعد فعلی `.gitignore` برای نادیده‌گرفتن رسانه و manifestهای runtime، تعداد ۱۴۶ blob زیر `user_uploads/` همچنان در Git tree ردیابی می‌شوند. این مجموعه شامل فایل‌های تصویری کاربر ۲، لوگوی برند، manifestها، فایل‌های محافظ `.htaccess`، markerهای مالکیت site و فایل‌های lock مهاجرت است. اضافه‌شدن الگوی ignore، فایل‌هایی را که قبلاً tracked شده‌اند از index یا تاریخچه Git خارج نمی‌کند.
- manifestهای ریشه `user_uploads/user_2/company_images/manifest.json` و `knowledge_images/manifest.json` از نظر Git blob SHA با نسخه‌های متناظر زیر `sites/{siteKey}/.../manifest.json` یکسان‌اند؛ هر manifest در دو مسیر tracked است. این یک نسخه‌برداری تکراری در repository است و لزوماً به معنی دو منبع runtime مستقل نیست.
- درخت شامل یک manifest خالی برای `storage/knowledge/user_1/{siteKey}/manifest.json` نیز هست؛ بنابراین tracked بودن فایل به‌تنهایی نشان نمی‌دهد آن فایل داده فعال یا متعلق به کاربر واقعی است.
- فایل `user_uploads/.htaccess` فقط `Options -Indexes` دارد و به‌تنهایی دسترسی مستقیم را مسدود نمی‌کند. زیرپوشه‌های رسانه بررسی‌شده برای لوگو، تصاویر شرکت و تصاویر محصول دارای `Require all denied` و `Deny from all` هستند؛ این کنترل در Apache وابسته به فعال بودن AllowOverride است و در Nginx یا وب‌سرورهای نادیده‌گیرنده .htaccess اعمال نمی‌شود.
- از آنجا که فایل‌های رسانه و manifest قبلاً در commitهای Git قرار گرفته‌اند، حذف آن‌ها از snapshot فعلی به‌تنهایی نسخه‌های تاریخی را پاک نمی‌کند. پیش از هر پاک‌سازی باید مشخص شود repository عمومی/خصوصی و داده‌ها مجاز به نگهداری در Git هستند؛ سپس backup، حذف کنترل‌شده از index، بررسی کل تاریخچه و در صورت وجود secret یا داده حساس، برنامه‌ریزی جداگانه برای پاک‌سازی history و تعویض credentialهای افشاشده لازم است.
- هیچ فایل کاربر، manifest، lock یا history در این مرحله حذف یا تغییر داده نشد. هیچ درخواست HTTP برای سنجش دسترسی مستقیم و هیچ بررسی روی هاست انجام نشده است.
