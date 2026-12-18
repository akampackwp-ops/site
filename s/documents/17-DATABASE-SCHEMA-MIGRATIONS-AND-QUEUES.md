# دیتابیس، schema زمان اجرا، صف‌ها و مهاجرت نسخه‌بندی‌شده

> این سند بر اساس کد شاخه `main` است. بررسی ایستا است؛ به دیتابیس محلی/production دسترسی نداشته‌ایم و هیچ SQL یا migration اجرا نشده است.

## 1) منبع حقیقت schema کجاست؟

در وضعیت فعلی یک فایل واحد و کامل برای ساخت تمام دیتابیس وجود ندارد. چند لایه موازی schema داریم:

1. `database/schema.sql`: خودش placeholder معرفی شده و فقط بخشی از جدول‌ها را تعریف می‌کند.
2. فایل‌های `schema.sql` کنار ماژول‌ها: مانند `modules/jobs/schema.sql`؛ تعریف محدود به همان قابلیت.
3. DDL زمان اجرا: کلاس‌هایی مانند `JobQueue`، `TopicPlanner`، `KnowledgeProcessingStore` و `auth_ensure_schema()` با `CREATE TABLE IF NOT EXISTS` یا `ALTER TABLE` جدول می‌سازند/تغییر می‌دهند.
4. جدول‌های ایجادشده در endpointها: بعضی قابلیت‌ها هنگام اولین درخواست جدول feedback/history خود را می‌سازند.

بنابراین قبل از تغییر جدول، تمام تعریف‌های مربوط در کد، schemaهای جانبی و دیتابیس واقعی آزمایشی را مقایسه کنید. وجود یک جدول در `database/schema.sql` اثبات نمی‌کند تعریف آن با DDL runtime یکسان است.

## 2) اختلاف قطعی content_topic_queue

تعریف در `database/schema.sql`:
- ستون `user_id` ندارد.
- unique index برابر `(site_key, title_hash)` است.
- index وضعیت برابر `(site_key, profile_hash, status, id)` است.

تعریف runtime در `TopicPlanner::ensureSchema()`:
- `user_id BIGINT UNSIGNED NOT NULL DEFAULT 0` دارد.
- unique index برابر `(user_id, site_key, title_hash)` است.
- index وضعیت برابر `(user_id, site_key, profile_hash, status, id)` است.
- اگر ستون user_id نباشد، آن را با مقدار پیش‌فرض صفر اضافه و indexها را جایگزین می‌کند.

این اختلاف برای tenancy حیاتی است: کلید یکتا و queryها در runtime user-scoped هستند. اجرای schema قدیمی به‌تنهایی ساختار لازم برای کد فعلی را فراهم نمی‌کند. DDL زمان اجرا را نیز بی‌بررسی روی دیتابیس production اجرا نکنید؛ تغییر index ممکن است روی داده‌های تکراری یا جدول بزرگ اثر بگذارد.

## 3) جدول jobs و رفتار JobQueue

فایل `modules/jobs/schema.sql` و `JobQueue::ensureTenantSchema()` ساختار مشابهی دارند:

| ستون/گروه | کاربرد |
|---|---|
| `user_id`, `site_id` | نسبت‌دادن job به tenant/user |
| `queue_name`, `job_type` | صف و نوع handler |
| `status` | pending، processing، success، failed و وضعیت‌های نمایشی دیگر |
| `payload_json`, `result_json` | ورودی و نتیجه JSON |
| `attempts`, `max_attempts`, `priority` | retry و ترتیب اجرا |
| `idempotency_key` | جلوگیری از ثبت تکراری در محدوده user |
| `scheduled_at`, `locked_at`, `started_at`, `finished_at` | زمان‌بندی و lease/ردیابی اجرا |
| `last_error` | آخرین خطا |

رفتار مهم:
- سازنده JobQueue جدول را در صورت نبود می‌سازد؛ ستون user_id و unique index قدیمی را نیز در صورت تشخیص شکل legacy اصلاح می‌کند.
- `enqueue()` ورودی را JSON می‌کند و در برخورد با duplicate idempotency key، شناسه job قبلی همان user را برمی‌گرداند.
- `claimNext()` با transaction و `SELECT ... FOR UPDATE` یک job واجد شرایط را claim می‌کند؛ اولویت بالاتر و سپس زمان/شناسه قدیمی‌تر جلوتر است.
- `acquireWorkerLock()` از MySQL `GET_LOCK` برای mutex سراسری worker در همان database استفاده می‌کند.
- `fail()` تا رسیدن به max_attempts وضعیت را pending و زمان تلاش بعدی را با تأخیرهای ۲، ۴، ۸ و ۱۵ ثانیه تنظیم می‌کند؛ پس از اتمام تلاش‌ها failed می‌شود.
- `recoverStale()` jobهای processing قدیمی‌تر از timeout (پیش‌فرض فراخوانی ۱۵ دقیقه) را به pending یا failed برمی‌گرداند.
- `get()` و `listJobs()` user را در query محدود می‌کنند؛ هنگام استفاده از آن‌ها userId درست و مورد اعتماد را پاس دهید.

### محدودیت اجرای worker فعلی

`modules/jobs/worker.php` فقط CLI است و در allowlist فعلی فقط queue آزمایشی `worker_test` را می‌پذیرد؛ فقط handler نوع `test.echo` را ثبت می‌کند. حلقه حداکثر ۱۰ job را در هر اجرا پردازش می‌کند. در نتیجه زیرساخت صف وجود دارد، اما این فایل به‌تنهایی worker واقعی تولید محتوا نیست. ثبت jobهای generation بدون handler متناظر به خطا می‌رسد و job fail/retry می‌شود.

فایل `run_worker.bat` مخصوص مسیر ثابت XAMPP ویندوز و queue آزمایشی `worker_test` است؛ برای سرور دیگر باید مسیر PHP و پروژه متناسب با محیط تنظیم شود. آن را بدون بررسی روی سرور production اجرا نکنید.

## 4) جدول‌های runtime دیگر

### KnowledgeProcessingStore

- `knowledge_processing_history`: تاریخچه پردازش به تفکیک user، site، process key، hash ورودی و نسخه پردازشگر.
- `knowledge_processing_locks`: قفل lane برای جلوگیری از پردازش هم‌زمان همان user/site/process.
- fingerprint از ساختار ورودی normalize‌شده و SHA-256 ساخته می‌شود.
- نتیجه completed برای همان fingerprint و processor_version قابل استفاده مجدد است.
- lease پیش‌فرض ۱۰ دقیقه است؛ وضعیت busy و پردازش stale باید در مصرف‌کننده درست مدیریت شوند.

### جدول‌های عملیات محتوا و بازخورد

بخشی از جدول‌ها در endpointها با DDL ساخته می‌شوند، از جمله queue/feedback/history و `ai_usage_logs`. برای schema کامل باید تمام `CREATE TABLE` و `ALTER TABLE`های PHP در کل مخزن استخراج و با دیتابیس واقعی تطبیق داده شوند. جست‌وجوی فقط `database/schema.sql` کافی نیست.

## 5) طراحی migration رسمی

پوشه `database/migrations/` در وضعیت فعلی فایل README دارد اما migration نسخه‌بندی‌شده‌ای مانند `001_...` ندارد. برای اضافه‌کردن migration:

1. از دیتابیس staging یک dump ساختار-only و فهرست indexها/FKها تهیه کنید؛ داده‌های حساس را وارد Git نکنید.
2. تمام DDLهای runtime و schemaهای ماژول را استخراج و برای هر جدول یک تعریف canonical بسازید.
3. وضعیت‌های legacy و تفاوت نسخه‌ها را مشخص کنید؛ فقط فرض نکنید همه نصب‌ها schema یکسان دارند.
4. برای هر تغییر، migration شماره‌دار با پیش‌شرط روشن، تغییر محدود، بررسی پس‌شرط و مسیر rollback یا دستور بازیابی تهیه کنید.
5. عملیات غیرقابل rollback (حذف ستون/جدول، تبدیل داده، پاک‌سازی) را جداگانه و با backup و تأیید مالک انجام دهید.
6. ابتدا روی clone دیتابیس اجرا کنید؛ شمارش رکوردها، unique conflicts، FK، nullability و indexها را قبل/بعد مقایسه کنید.
7. migration را در یک تراکنش فرض نکنید؛ MySQL DDL ممکن است implicit commit داشته باشد.
8. اجرای migration باید قابل ردیابی باشد؛ جدول ثبت نسخه migration و جلوگیری از اجرای دوباره لازم است.
9. بعد از اجرای موفق، DDL runtime را با schema canonical همگام کنید تا هر بار درخواست وب migration پنهان و کنترل‌نشده انجام ندهد.
10. برنامه rollback را واقعاً روی clone آزمایش کنید.

## 6) قواعد ایمنی برای تغییر schema

- هیچ migration مخرب یا تغییر داده production بدون تأیید صریح مالک انجام نشود.
- قبل از تغییر unique index، duplicateهای موجود را گزارش کنید؛ حذف خودکار رکوردهای تکراری مجاز نیست.
- قبل از افزودن NOT NULL، تعداد NULLها و مقداردهی backfill را بررسی کنید.
- قبل از افزودن FK، orphan rows را پیدا کنید و تصمیم اصلاح را ثبت کنید.
- برای جدول‌های بزرگ، زمان lock و روش online DDL را در نسخه واقعی MySQL/MariaDB بررسی کنید.
- DDL runtime در constructor یا اولین درخواست ممکن است برای کاربر وب latency، permission failure یا race ایجاد کند؛ migrationهای کنترل‌شده ترجیح دارند.
- نسخه MariaDB محلی گزارش‌شده در سابقه پروژه 10.4.21 بوده، اما نسخه دیتابیس محیط مقصد باید جداگانه تأیید شود.

## 7) CI و تست‌ها

`.github/workflows/php-lint.yml` با PHP 8.2 فایل‌های PHP را با `php -l` بررسی می‌کند. این workflow:
- syntax را بررسی می‌کند، نه صحت SQL، اتصال PDO، سازگاری migration یا رفتار runtime.
- تست یکپارچه دیتابیس، تست صف، تست concurrency و rollback اجرا نمی‌کند.
- نتیجه موفق یک commit قدیمی را نمی‌توان به HEAD جدید تعمیم داد؛ وضعیت CI باید برای commit جاری جداگانه بررسی شود.

### چک‌لیست تست باز

- [ ] استخراج schema کامل دیتابیس staging و مقایسه با تمام DDLهای runtime.
- [ ] تهیه schema canonical برای هر جدول و ثبت FK/unique/index.
- [ ] رفع اختلاف `content_topic_queue` بین فایل پایه و TopicPlanner.
- [ ] تست JobQueue روی MariaDB/MySQL هدف: enqueue، duplicate idempotency، claim هم‌زمان، complete، fail و stale recovery.
- [ ] تست mutex با دو worker هم‌زمان و بررسی آزادسازی lock هنگام خطا/قطع اتصال.
- [ ] ثبت handlerهای واقعی موردنیاز یا جلوگیری از enqueue job type بدون handler.
- [ ] تست KnowledgeProcessingStore: cache hit، ورودی/نسخه متفاوت، lease فعال، lease منقضی و دو درخواست هم‌زمان.
- [ ] طراحی و اجرای migration شماره‌دار روی clone با بررسی پس‌شرط و rollback.
- [ ] افزودن تست‌های integration و migration به CI؛ lint فعلی کافی نیست.
- [ ] اجرای هیچ‌یک از موارد بالا در این مرحله ادعا نمی‌شود.

## Endpoint نظرسنجی اعلان‌ها و schema

`modules/feedback/poll.php` یک endpoint پرتکرار و صرفاً خواندنی است؛ نباید در آن `CREATE TABLE` یا `ALTER TABLE` اجرا شود. ایجاد جدول‌های اعلان و بازخورد در مسیرهای مربوط به ثبت/مدیریت بازخورد و عملیات باقی می‌ماند. polling اکنون وجود جدول‌های وابسته را بررسی می‌کند و اگر جدول اصلی اعلان‌ها هنوز ساخته نشده باشد، پاسخ خالی و موفق برمی‌گرداند؛ ستون `keyword_tags_activated` نیز فقط در صورت وجود خوانده می‌شود و هرگز از مسیر polling اضافه نمی‌شود. تست regression ایستا این قرارداد را کنترل می‌کند. این تغییر جایگزین migration نسخه‌دار برای دیتابیس production نیست.


### فهرست jobهای سراسری و tenant

متد `JobQueue::listJobs()` اکنون وقتی `userId` برابر null است از شرط `user_id IS NULL` استفاده می‌کند و برای tenant مشخص از `user_id = :user_id` بهره می‌برد. این اصلاح باعث می‌شود jobهای سراسری به‌درستی قابل فهرست باشند و scope کاربر به‌صورت صریح باقی بماند.

### جداسازی بازیابی jobهای منقضی‌شده بر اساس صف
- `JobWorker::processOne` هنگام بازیابی jobهای stale، نام صف فعال را به `JobQueue::recoverStale` می‌دهد. بنابراین اجرای worker یک صف (از جمله صف آزمایشی `worker_test`) وضعیت jobهای در حال پردازش صف‌های دیگر را تغییر نمی‌دهد.
- نام صف در بازیابی محدود و با bind parameter به SQL افزوده می‌شود؛ بازیابی بدون تعیین صف برای فراخوانی‌های مدیریتی قدیمی همچنان امکان‌پذیر است. تست رگرسیون ایستا این جداسازی را بررسی می‌کند.

### محدودیت اندازه داده‌های صف job
- نام صف، نوع job، کلید idempotency، اولویت و شناسه‌های tenant پیش از INSERT اعتبارسنجی می‌شوند؛ payload ورودی و نتیجه هر job حداکثر یک مگابایت JSON هستند.
- متن خطای ذخیره‌شده در ستون `TEXT` به حداکثر ۶۰٬۰۰۰ بایت محدود می‌شود و با `mb_strcut` در مرز نویسه UTF-8 بریده می‌شود تا خطاهای چندبایتی از سقف بایتی ستون عبور نکنند.
- تست رگرسیون ایستا این سقف‌ها را کنترل می‌کند؛ آزمون دیتابیس واقعی و رفتار retry در staging همچنان لازم است.


### مالکیت انحصاری اجرای هر job
- هر بار claim موفق، یک token تصادفی ۲۵۶ بیتی در ستون nullable به نام `lock_token` ثبت و همراه job به handler تحویل می‌شود.
- complete و fail فقط با همان token ثبت‌شده اجازه تغییر وضعیت دارند؛ worker قدیمی پس از stale recovery یا claim مجدد نمی‌تواند نتیجه یا خطای خود را روی اجرای جدید بنویسد.
- بازیابی stale token قبلی را پاک می‌کند و schema قدیمی با افزودن ستون nullable سازگار می‌شود.
- تست regression ایستا این قرارداد را کنترل می‌کند؛ آزمون رقابت واقعی دو worker و migration روی نسخه MariaDB مقصد همچنان در staging لازم است.

- افزودن ستون `lock_token` در درخواست‌های هم‌زمان در برابر race مهاجرت additive مقاوم است: اگر ALTER شکست بخورد، وجود واقعی ستون دوباره بررسی می‌شود و فقط در صورت تأیید وجود ستون، خطای هم‌زمانی نادیده گرفته می‌شود؛ خطاهای دیگر همچنان propagate می‌شوند.


### ممیزی تکمیلی worker و دامنه idempotency

بررسی مستقیم `JobQueue.php`، `JobWorker.php`، `worker.php` و README ماژول:

- برخلاف متن قدیمی این سند، allowlist واقعی `worker.php` فقط `worker_test` است؛ queue با نام `generation` از CLI رد می‌شود. تنها handler ثبت‌شده `test.echo` است. README ماژول نیز آن را اسکلت اولیه و فاقد منطق تجاری معرفی می‌کند؛ فایل JavaScript ماژول فقط placeholder است.
- اجرای worker فقط از CLI مجاز است، mutex سراسری database را با `GET_LOCK` می‌گیرد و در هر اجرا حداکثر ۱۰ job را پردازش می‌کند. این mutex همه queueهای همان database را به‌صورت مشترک serialize می‌کند؛ بنابراین parallelism مستقل برای queueها در این runner وجود ندارد.
- `enqueue()` مقدار پیش‌فرض `maxAttempts=5` دارد، درحالی‌که schema مقدار پیش‌فرض ستون را ۳ تعریف کرده است. چون enqueue مقدار را صریح می‌فرستد، jobهای ساخته‌شده از این متد پیش‌فرض ۵ تلاش می‌گیرند؛ درج مستقیم SQL یا callerهای دیگر ممکن است رفتار متفاوت داشته باشند.
- unique idempotency index برابر `(user_id, idempotency_key)` است و lookup تکراری نیز فقط user را محدود می‌کند؛ `site_id`، `queue_name` و `job_type` در دامنه یکتایی نیستند. بنابراین دو سایت متعلق به یک کاربر با یک کلید یکسان، یا دو نوع job/صف متفاوت با آن کلید، ممکن است به یک job قبلی اشاره کنند. تولیدکننده کلید باید این ابعاد را در خود کلید encode کند یا schema/قرارداد دامنه را تغییر دهد.
- `JobWorker::processOne()` پس از خطا `fail()` را فراخوانی می‌کند؛ اگر خطا با پیشوند `AI_CONNECTION_UNAVAILABLE:` باشد، بدون بررسی نتیجه fail و بدون بررسی اینکه job واقعاً pending مانده یا به failed رسیده، پاسخ `retry_scheduled` برمی‌گرداند. در آخرین تلاش، `fail()` وضعیت را failed می‌کند اما پاسخ worker همچنان retry_scheduled و متن «دوباره تلاش می‌شود» است؛ گزارش وضعیت می‌تواند گمراه‌کننده باشد.
- `fail()` و `complete()` تغییر وضعیت را به lock_token جاری محدود می‌کنند؛ بااین‌حال worker نتیجه boolean متد fail را نادیده می‌گیرد و خطای مالکیت/عدم ثبت شکست را در پاسخ مستقل گزارش نمی‌کند.
- `recoverStale()` پس از ۱۵ دقیقه job را فوراً pending می‌کند اگر تلاش باقی باشد؛ تأخیر backoff برای بازیابی stale اعمال نمی‌شود. سقف تلاش همچنان رعایت می‌شود و jobهای تمام‌شده failed می‌شوند.
- این بررسی ایستا است؛ هیچ job واقعی enqueue یا اجرا نشده، هیچ worker CLI اجرا نشده و concurrency، retry و idempotency در دیتابیس آزمایش نشده‌اند.


### ممیزی تکمیلی صفحه تاریخچه در ماژول jobs و تفکیک سایت

- `modules/jobs/index.php` در عمل رابط تاریخچه مقالات منتشرشده است، نه رابط صف `jobs`. query تاریخچه با `user_id` و `status='published'` فیلتر می‌شود، اما `site_key` را محدود نمی‌کند؛ درحالی‌که جدول `content_topic_queue` کلید و index مستقل برای user/site/profile دارد.
- اگر یک حساب بیش از یک سایت وردپرسی داشته باشد، صفحه می‌تواند مقاله‌های منتشرشده همه سایت‌های همان کاربر را در یک فهرست ترکیب کند. query مقدار `site_key` را برمی‌گرداند، اما هنگام ساخت لینک وردپرس از یک `wp_site_url` واحد که از تنظیمات فعلی کاربر خوانده شده استفاده می‌شود؛ بنابراین لینک مقاله متعلق به سایت دیگر ممکن است به دامنه فعلی با همان post_id ساخته شود و به مقاله اشتباه یا صفحه ناموجود برسد.
- این مسئله به‌خودی‌خود نشت بین دو حساب کاربری نیست؛ محدودیت مشاهده‌شده در مرز چند سایت متعلق به یک user است. اگر محصول عمداً فقط یک سایت برای هر user پشتیبانی کند، اثر عملی محدودتر است؛ اما ساختار داده و site_key نشان می‌دهد این فرض باید صریح و مستند شود.
- پیشنهاد: تاریخچه باید site context مشخص داشته باشد و query با `user_id + site_key` محدود شود؛ URL هر ردیف نیز از آدرس همان سایت استخراج/ذخیره شود، نه تنظیم جاری مشترک. تا زمان این اصلاح، وضعیت پشتیبانی چندسایتی باید روشن باشد. این ممیزی ایستا است و هیچ حساب یا دیتابیسی آزمایش نشده است.

### محدودیت site scope در API خواندن صف

بازبینی کامل `JobQueue::get()` و `listJobs()` نشان داد هر دو متد می‌توانند با `user_id` محدود شوند، اما پارامتر یا شرطی برای `site_id` و `queue_name` ندارند. بنابراین اگر یک user چند سایت یا چند صف داشته باشد، `listJobs()` همه jobهای همان user را در یک نتیجه مخلوط می‌کند و `get()` نیز فقط مالکیت user را کنترل می‌کند، نه تعلق job به سایت جاری.

این مورد به‌تنهایی دسترسی بین دو user ایجاد نمی‌کند و در وضعیت فعلی UI صف عملیاتی کامل وجود ندارد؛ اما برای هر رابط چندسایتی آینده، تکیه بر این متدها بدون کنترل اضافی باعث اختلاط داده در سطح سایت می‌شود. پیشنهاد: API خواندن را با `site_id` و در صورت نیاز `queue_name` scope کنید، یا قرارداد تک‌سایتی بودن را صریح enforce کنید؛ caller نیز باید شناسه سایت را از اتصال معتبر همان کاربر بگیرد، نه از ورودی آزاد درخواست.

این finding ایستا است؛ caller عملیاتی و رفتار چندسایتی این دو متد در runtime آزمایش نشده است.