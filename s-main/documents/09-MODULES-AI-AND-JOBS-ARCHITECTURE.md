# مرحله ۵ از ۲۰ — معماری ماژول‌ها، سرویس هوش مصنوعی و صف وظایف

> این سند مسیرهای اصلی اجرای قابلیت‌ها را از روی کد فعلی شاخه main توضیح می‌دهد. وضعیت‌های «پیاده‌سازی‌شده»، «آزمایشی» و «آماده بهره‌برداری» از هم جدا شده‌اند. هیچ درخواست AI، job، انتشار یا اتصال خارجی در این مرحله اجرا نشده است.

## ۱. رجیستری و ورودی ماژول‌ها

فایل مرجع: `config/modules.php`

این فایل یک آرایه از شناسه ماژول به دو مقدار اصلی می‌دهد:
- `label`: عنوانی که در رابط استفاده می‌شود.
- `entry`: فایل PHP که از ورودی مرکزی بارگذاری می‌شود.

شناسه‌های ثبت‌شده فعلی:
- `dashboard`
- `model-title-test`
- `user-management`
- `seo-analysis-history`
- `content-operations`
- `keyword-bank`
- `image-style-library`
- `prepared-messages`
- `feedback-inbox`
- `wordpress-publishing`
- `instagram-connect`
- `jobs`
- `seo-check`
- `not_found`

### نقش index.php
- درخواست را از bootstrap، helpers، security و auth عبور می‌دهد.
- اگر PDO یا کاربر فعال در دسترس نباشد، کاربر به login هدایت می‌شود.
- فهرست ماژول‌ها را از config می‌خواند.
- شناسه ماژول از query string دریافت می‌شود و مقدار پیش‌فرض dashboard است.
- برای admin و customer محدودیت مسیریابی اعمال می‌کند.
- سپس header، فایل entry ماژول و footer را include می‌کند.

### محدودیت مهم
این رجیستری به‌تنهایی مجوز endpointهای مستقل را کنترل نمی‌کند. فایل‌هایی مانند `publish.php` یا `generate_caption.php` ممکن است مستقیماً فراخوانی شوند؛ پس کنترل auth/role/CSRF/ownership باید در خود endpoint نیز باشد. همچنین محدودیت‌های index.php جایگزین کنترل مجوز داخل فایل‌های include شده نیست.

## ۲. گروه‌بندی عملی ماژول‌ها

| حوزه | شناسه‌ها و مسیرهای اصلی | نقش کلی |
|---|---|---|
| مدیریت سیستم | dashboard، user-management | تنظیمات سراسری، کاربران، تنظیمات AI و مدیریت محتوا |
| تولید محتوا | wordpress-publishing، content-operations، keyword-bank، model-title-test | پروفایل سایت، موضوع، تیتر و گردش تولید |
| SEO | seo-check، seo-analysis-history | تحلیل و تاریخچه گزارش |
| رسانه و دانش | image-style-library، knowledge_base | تصاویر، اسناد و منابع دانشی |
| شبکه اجتماعی | instagram-connect، prepared-messages | ساخت کپشن/تصویر و محتوای آماده |
| عملیات پس‌زمینه | jobs | صف، worker و تاریخچه job |
| تعامل کاربر | feedback-inbox | پیشنهادها و اعلان‌ها |

نام ماژول و عنوان نمایشی الزاماً یکسان نیستند. هنگام تغییر route، هر دو محل config و index و همچنین لینک‌های UI را بررسی کن.

## ۳. الگوی رایج یک ماژول

در ماژول‌های جدیدتر معمولاً این تفکیک دیده می‌شود:
- `index.php`: رابط کاربری یا فرم.
- endpoint مستقل PHP: دریافت درخواست و اعتبارسنجی.
- `services/`: منطق قابل استفاده مجدد و اتصال به سرویس بیرونی.
- `assets/js/`: رفتار مرورگر.
- `assets/css/`: ظاهر ماژول.
- `README.md`: وضعیت و نکات عملیاتی، در ماژول‌هایی که مستند شده‌اند.

اما این الگو در کل مخزن یکدست نیست. بعضی endpointها کنار فایل view قرار دارند و بعضی ماژول‌ها منطق را در فایل بزرگ PHP نگه می‌دارند. قبل از افزودن فایل جدید، ساختار همان حوزه را رعایت کن و بدون نیاز معماری موازی نساز.

## ۴. لایه هوش مصنوعی

مسیرها:
- `modules/dashboard/services/AIProviderInterface.php`
- `modules/dashboard/services/OpenAIProvider.php`
- `modules/dashboard/services/AIProviderSettings.php`
- `modules/dashboard/services/AIProviderRouter.php`
- `modules/dashboard/services/AIProviderFactory.php`

### قرارداد Provider
رابط `AIProviderInterface` دو متد دارد:
- `getName()`
- `generate(array $messages, array $options = [])`

Provider باید پیام‌ها و گزینه‌ها را دریافت کند و پاسخ ساختاریافته‌ای شامل content و اطلاعات مدل/مصرف برگرداند.

### تنظیمات فعلی AI
در `AIProviderSettings.php`:
- provider پیش‌فرض OpenAI است.
- کلید API از `app_secret_get()` خوانده می‌شود؛ نباید در کد یا log چاپ شود.
- timeout بین ۵ تا ۱۸۰ ثانیه محدود می‌شود.
- max_retries بین صفر تا سه محدود می‌شود.
- اولویت مدل‌ها از secretهای `openai_model_priority_1..3` خوانده می‌شود.
- allowlist فعلی مدل‌ها: `gpt-6-luna`، `gpt-5.4-mini` و `gpt-4o-mini`.
- اگر اولویت معتبر ذخیره نشده باشد، همین سه مدل با همین ترتیب fallback هستند.
- مدل اول priority به عنوان default_model معتبر و authoritative می‌شود.

این مقادیر وضعیت فعلی کد است؛ اگر پنل مدیر یا secret store تغییر کند، این سند باید با آن به‌روز شود. فهرست قدیمی مدل‌ها در سندها را بدون بررسی تنظیمات runtime مبنا قرار نده.

### OpenAIProvider
- از PHP cURL برای درخواست به `/chat/completions` استفاده می‌کند.
- کلید در Authorization Bearer قرار می‌گیرد.
- پیام‌ها، model و گزینه‌های پشتیبانی‌شده در payload ارسال می‌شوند.
- reasoning_effort فقط مقادیر minimal، low، medium و high را می‌پذیرد.
- max_completion_tokens بر max_tokens اولویت دارد.
- پاسخ HTTP ناموفق، JSON نامعتبر، متن خالی یا نبود content به exception تبدیل می‌شود.
- خروجی شامل provider، model، content، finish_reason، usage و request_id است.

### AIProviderRouter
- provider ثبت‌شده را پیدا می‌کند و مدل‌ها را به ترتیب اولویت امتحان می‌کند.
- maxRetries در تنظیمات به ۰ تا ۳ محدود می‌شود.
- برای برخی خطاهای اتصال/دسترس‌پذیری retry با تأخیرهای افزایشی دارد.
- مدل ناموجود می‌تواند باعث fallback به مدل بعدی شود.
- پاسخ خالی یا ناقص، از جمله finish_reason=length، خروجی موفق تلقی نمی‌شود.
- برای مدل‌های GPT-6 و GPT-5.6، در صورت نیاز reasoning_effort پیش‌فرض medium اعمال می‌شود و برخی پارامترهای ناسازگار حذف می‌شوند.
- نتیجه شامل مدل انتخاب‌شده، تعداد مدل‌های امتحان‌شده و fallback_used است.

### قواعد توسعه AI
1. کلید API فقط از secret store خوانده شود.
2. مدل را در endpointهای پراکنده hardcode نکن؛ از تنظیمات مرکزی پیروی کن مگر قابلیت واقعاً استثنای مستند داشته باشد.
3. خطای اتصال را از خطای محتوایی/اعتبارسنجی جدا کن.
4. خروجی خالی، ناقص یا بریده‌شده را ذخیره یا به کاربر به‌عنوان موفقیت نشان نده.
5. retry و fallback نباید هزینه نامحدود ایجاد کنند.
6. پیش از تغییر مدل/پارامترها، سازگاری API و محدودیت هر مدل را بررسی کن.
7. log نباید API key، token، متن خصوصی کاربر یا payload حساس را افشا کند.

## ۵. صف وظایف و worker

مسیرها:
- `modules/jobs/services/JobQueue.php`
- `modules/jobs/services/JobWorker.php`
- `modules/jobs/worker.php`
- `modules/jobs/index.php`
- `modules/jobs/README.md`

### جدول jobs
`JobQueue::__construct()` متد `ensureTenantSchema()` را اجرا می‌کند و جدول `jobs` را در صورت نیاز می‌سازد. schema شامل:
- user_id و site_id
- queue_name و job_type
- status و payload_json و result_json
- attempts و max_attempts و priority
- idempotency_key و scheduled_at
- locked_at، started_at، finished_at و last_error

کد علاوه بر CREATE TABLE، برخی تغییرات سازگاری schema مانند افزودن user_id و اصلاح unique index idempotency را با ALTER TABLE انجام می‌دهد. بنابراین ساختن JobQueue ممکن است DDL اجرا کند؛ این constructor صرفاً خواندنی نیست.

### enqueue
- queueName و jobType خالی پذیرفته نمی‌شوند.
- payload با JSON_THROW_ON_ERROR کد می‌شود.
- maxAttempts بین ۱ تا ۲۵۵ محدود است.
- در برخورد با unique idempotency key، تلاش می‌شود شناسه job قبلی برای همان user برگردانده شود.
- کلید idempotency باید برای یک عملیات منطقی پایدار و tenant-aware انتخاب شود.

### claim و اجرای worker
- `claimNext()` transaction باز می‌کند و یک job due با status=pending را با FOR UPDATE انتخاب می‌کند.
- ترتیب انتخاب: priority بالاتر، زمان schedule قدیمی‌تر، سپس id.
- وضعیت به processing تغییر می‌کند و attempts افزایش می‌یابد.
- payload_json به آرایه decode می‌شود.
- `JobWorker` پیش از claim، jobهای stale قدیمی‌تر از ۱۵ دقیقه را recover می‌کند.
- handler با jobType ثبت می‌شود؛ اگر handler وجود نداشته باشد job fail می‌شود.
- handler باید نتیجه قابل serialize برگرداند؛ نتیجه در result_json ثبت می‌شود.

### retry و recovery
- `fail()` در صورت باقی‌ماندن attempt، job را pending و زمان اجرای مجدد را با تأخیر ۲، ۴، ۸ یا ۱۵ ثانیه تنظیم می‌کند.
- پس از تمام شدن تلاش‌ها status به failed می‌رود.
- `recoverStale()` jobهای processing قدیمی را به pending یا failed بازمی‌گرداند.
- وضعیت موفق در این پیاده‌سازی `success` نام دارد؛ آن را با `completed` اشتباه نگیر.
- `get()` در صورت userId مشخص، فقط همان user را می‌خواند؛ اگر userId null باشد فقط jobهای global با user_id IS NULL را برمی‌گرداند.
- `listJobs()` بر اساس userId فیلتر می‌کند و limit را تا ۲۰۰ محدود می‌کند.

### اجرای CLI
- `worker.php` فقط CLI را می‌پذیرد؛ درخواست HTTP با 403 رد می‌شود.
- نام queue فقط `worker_test` یا `generation` پذیرفته می‌شود.
- حداکثر ۱۰ job در هر اجرا پردازش می‌شود.
- handler ثبت‌شده فعلی فقط `test.echo` است.
- فایل README فعلی ماژول jobs هنوز آن را «اسکلت اولیه، بدون منطق تجاری» می‌نامد؛ این توصیف با وجود پیاده‌سازی عمومی queue/worker دقیق نیست، اما handler تجاری واقعی نیز هنوز در worker ثبت نشده است.
- در نتیجه وجود queue infrastructure را با فعال بودن تولید واقعی در پس‌زمینه یکی ندان.

### نکته مهم درباره lock
`JobQueue` متدهای `acquireWorkerLock()` و `releaseWorkerLock()` را برای MySQL advisory lock دارد. وجود این متدها به‌تنهایی ثابت نمی‌کند worker فعلی آن‌ها را فراخوانی می‌کند؛ پیش از تغییر concurrency یا اجرای چند worker، تمام call siteها را جست‌وجو کن.

## ۶. ارتباط AI و صف

در `JobWorker` خطایی با پیشوند `AI_CONNECTION_UNAVAILABLE:` به پاسخ retry_scheduled تبدیل می‌شود و زمان پیشنهادی retry به caller برمی‌گردد. خود JobQueue نیز هنگام fail زمان scheduled_at را تنظیم می‌کند. این دو لایه باید هنگام تغییر retry با هم بررسی شوند تا زمان‌بندی دوبار اعمال یا وضعیت اشتباه گزارش نشود.

نکته دیگر: `worker.php` فعلی handler واقعی AI ثبت نمی‌کند؛ پس پیام‌های retry در JobWorker به‌تنهایی به معنای اتصال کامل صف به تولید محتوا نیستند.

## ۷. مرزهای عملیاتی و خطرها

- ساختن JobQueue ممکن است schema دیتابیس را تغییر دهد.
- worker ممکن است jobها را claim و وضعیتشان را تغییر دهد.
- handler می‌تواند هر عملیات خارجی را اجرا کند؛ فقط handlerهای ثبت‌شده و payload آن‌ها را امن فرض کن.
- retry می‌تواند هزینه سرویس خارجی یا اثر جانبی را تکرار کند؛ handlerهای غیر idempotent باید طراحی محافظ داشته باشند.
- stale recovery ممکن است jobی را که واقعاً هنوز در حال اجراست دوباره قابل اجرا کند؛ timeout باید از حداکثر زمان اجرای معتبر بیشتر باشد.
- `last_error` تا ۶۰٬۰۰۰ نویسه ذخیره می‌شود؛ از ذخیره token و secret در exception message جلوگیری کن.
- در حال حاضر worker از طریق این فایل فقط یک handler آزمایشی دارد؛ برای فعال‌سازی queue واقعی باید handler، ثبت job، اجرای زمان‌بندی‌شده، مانیتورینگ و تست recovery تکمیل شوند.

## ۸. چک‌لیست تغییرات در ماژول‌ها و صف

- [ ] route و نقش مجاز در `config/modules.php` و `index.php` بررسی شد.
- [ ] endpoint مستقیم نیز auth، role، CSRF و ownership مستقل دارد.
- [ ] ورودی کاربر پیش از ذخیره یا فراخوانی سرویس اعتبارسنجی شد.
- [ ] منطق business از view جدا نگه داشته شد.
- [ ] هر job به user/site درست منتسب است.
- [ ] idempotency key از tenant و هویت عملیات مشتق شده است.
- [ ] handler قبل از ثبت در worker تعریف و خطاهایش کنترل شده‌اند.
- [ ] رفتار retry، timeout، stale recovery و side effectها بررسی شده‌اند.
- [ ] AI از factory/router مرکزی و secret store استفاده می‌کند.
- [ ] پاسخ ناقص یا نامعتبر به موفقیت تبدیل نمی‌شود.
- [ ] اجرای CLI فقط با queue و handler مورد انتظار انجام می‌شود.

## ۹. موارد نیازمند تست واقعی

1. تست نقش‌ها و دسترسی مستقیم به همه routeهای رجیستری.
2. تست endpointهای مستقل بدون session، با CSRF نامعتبر و userId متعلق به کاربر دیگر.
3. تست AI با کلید و حساب آزمایشی، خطاهای 429/5xx، timeout، مدل ناموجود و finish_reason=length.
4. تست هزینه واقعی و شمارش درخواست‌های retry/fallback.
5. تست enqueue تکراری با idempotency key در دو درخواست هم‌زمان.
6. تست claim هم‌زمان از دو worker و اطمینان از عدم اجرای دوباره job.
7. تست crash worker و recoverStale در زمان‌بندی کنترل‌شده.
8. تست handler دارای side effect با idempotency واقعی.
9. پیاده‌سازی و تست handlerهای تجاری مورد نیاز؛ در وضعیت فعلی worker فقط test.echo را ثبت می‌کند.
10. بررسی call siteهای acquireWorkerLock/releaseWorkerLock و تصمیم مستند درباره concurrency.


### قفل سراسری worker

اسکریپت CLI در `modules/jobs/worker.php` پیش از پردازش صف، قفل دیتابیس `JobQueue::acquireWorkerLock()` را می‌گیرد. اگر worker دیگری قفل را داشته باشد، اجرای دوم بدون پردازش کارها خارج می‌شود. قفل در بلوک `finally` آزاد می‌شود تا خطاهای زمان پردازش نیز مسیر آزادسازی را طی کنند. این قفل بر مبنای نام دیتابیس است و در نتیجه workerهای صف‌های مختلف همان دیتابیس را نیز سریالی می‌کند. رفتار قفل باید با چند process واقعی روی MySQL/MariaDB در staging آزمایش شود.


### اعتبارسنجی لینک‌های تاریخچه مقاله

در `modules/jobs/index.php` آدرس سایت ذخیره‌شده پیش از ساخت لینک مقاله باید scheme از نوع HTTP/HTTPS داشته باشد، host غیرخالی داشته باشد و فاقد user/password و کاراکترهای کنترلی باشد. در غیر این صورت لینک وردپرس نمایش داده نمی‌شود؛ این کار از تبدیل مقدار تنظیمات tenant به لینک‌هایی با scheme اجرایی مانند `javascript:` جلوگیری می‌کند.


تا زمانی که handler واقعی تولید محتوا ثبت نشده، CLI worker فقط صف `worker_test` را می‌پذیرد. صف `generation` از allowlist حذف شده تا worker آزمایشی با handler محدود `test.echo`، jobهای تولید محتوای واقعی را claim نکند و به‌اشتباه به حالت failed/retry نبرد.
