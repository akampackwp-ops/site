# عملیات اجرایی، وابستگی‌های PHP و ارتباط با سرویس‌های بیرونی

> این سند توصیف کد فعلی شاخه `main` است، نه تأیید نصب یا استقرار موفق. هیچ credential، token یا مقدار محرمانه‌ای در این سند درج نشده است.

## 1) پیکربندی زمان اجرا

### Bootstrap

`app/bootstrap.php` تنظیمات مشترک را بارگذاری می‌کند:
- منطقه زمانی PHP به‌صورت ثابت `Asia/Tehran` است.
- برای درخواست وب session شروع می‌شود؛ در CLI session شروع نمی‌شود.
- `APP_ROOT` و `APP_ENV` تعریف می‌شوند.
- کلاس‌های JSON storage، database، security، KnowledgeProcessingStore و JobQueue بارگذاری می‌شوند.
- تنظیم اتصال از `config/database.php` خوانده می‌شود.
- پس از اتصال، timezone نشست دیتابیس با offset ثابت `+03:30` تنظیم می‌شود.
- اگر اتصال دیتابیس شکست بخورد، PDO برابر null می‌شود و خطا با `error_log` ثبت می‌شود تا بعضی صفحه‌ها بتوانند خطای کنترل‌شده نمایش دهند.

**نکته عملیاتی:** مقدار `APP_ENV` در bootstrap فعلی به‌صورت ثابت `development` تعریف شده است؛ این متغیر را نشانه تشخیص خودکار محیط production فرض نکنید. قبل از استقرار عمومی، تفکیک development/production و رفتار نمایش خطا باید به‌صورت صریح طراحی و بررسی شود.

### اتصال دیتابیس

- `config/database.php` تنظیمات محلی پیش‌فرض دارد و کامنت فایل تصریح می‌کند credential واقعی production نباید commit شود.
- `app/database.php` از PDO با exception mode، fetch associative و native prepares استفاده می‌کند.
- `config/database_connection.php` یک مسیر اتصال قدیمی/موازی با helper مستقل دارد؛ قبل از افزودن تنظیم جدید بررسی کنید کدام مسیر در ماژول موردنظر استفاده می‌شود.
- نمونه فایل environment استاندارد و loader عمومی متغیرهای محیطی در مسیر بررسی‌شده مشاهده نشد. تنظیمات GSC در `config/google-search-console.php` می‌تواند از secret store یا متغیرهای محیطی `GSC_CLIENT_ID`، `GSC_CLIENT_SECRET` و `GSC_REDIRECT_URI` بخواند.

برای محیط واقعی، credential دیتابیس را خارج از repository و با دسترسی محدود نگه دارید. فایل config واقعی، dump دیتابیس، log، ZIP پشتیبان و پوشه storage نباید به‌صورت عمومی قابل دریافت باشند.

## 2) منطقه زمانی و زمان‌بندی

- PHP از `Asia/Tehran` استفاده می‌کند.
- نشست MySQL/MariaDB با `+03:30` تنظیم می‌شود تا `NOW()` با convention فعلی PHP هماهنگ باشد.
- helper تاریخ شمسی نیز مقادیر DATETIME را زمان محلی تهران فرض می‌کند.
- تغییر timezone فقط در یک لایه کافی نیست؛ زمان PHP، SQL، worker، نمایش UI و timestamp سرویس‌های خارجی باید هماهنگ بررسی شوند.
- `modules/jobs/run_worker.bat` یک launcher محلی ویندوزی با مسیر ثابت XAMPP است؛ این فایل scheduler دائمی یا راهکار استقرار Linux نیست.
- worker فقط CLI است و در هر اجرا حداکثر ۱۰ job را بررسی می‌کند. در کد فعلی handler ثبت‌شده فقط `test.echo` است؛ صف `generation` به‌تنهایی به معنی فعال بودن تولید واقعی زمان‌بندی‌شده نیست.
- در فایل‌های بررسی‌شده cron entry عملیاتی و برنامه زمان‌بندی production مستند/تعریف نشده است.

پیش از فعال‌سازی scheduler واقعی، باید فرمان، queue مجاز، تعداد worker هم‌زمان، بازه اجرا، timeout، قفل، retry، مانیتورینگ و روش توقف مشخص شوند. از اجرای worker روی URL عمومی خودداری کنید.

## 3) نیازمندی‌های PHP و افزونه‌ها

کد از امکانات جدید PHP مانند typed properties، return types، null coalescing assignment، `str_ends_with`، `JSON_THROW_ON_ERROR` و arrow functions استفاده می‌کند؛ برای اجرا حداقل PHP 8.0 لازم است. نسخه دقیق هدف باید در محیط واقعی تثبیت و با CI همسان شود.

افزونه‌ها/قابلیت‌های موردنیاز که از مسیرهای کد قابل شناسایی‌اند:

| قابلیت | محل استفاده | پیامد نبودن |
|---|---|---|
| PDO MySQL | اتصال دیتابیس | پنل و ماژول‌های وابسته در دسترس نیستند |
| cURL | ارتباط با OpenAI، Chirpie، WordPress و جست‌وجوی بیرونی | درخواست‌های بیرونی شکست می‌خورند |
| OpenSSL | رمزنگاری AES-256-GCM و HTTPS | ذخیره/خواندن secrets و تنظیمات رمزنگاری‌شده مختل می‌شود |
| Fileinfo | تشخیص MIME فایل‌های آپلودی | اعتبارسنجی فایل تصویری انجام نمی‌شود |
| GD | برش و تبدیل تصویر Instagram | آماده‌سازی تصویر Instagram انجام نمی‌شود |
| mbstring | طول/پردازش متن UTF-8 | مسیرهای متنی وابسته ممکن است خطا دهند |
| JSON | payloadها و تنظیمات | ساختار داده‌ها قابل پردازش نیست |
| PHP sessions | ورود، CSRF و وضعیت کاربر | جریان session/auth مختل می‌شود |

این جدول فهرست کامل و قطعی همه نیازمندی‌ها نیست؛ باید با نسخه PHP هدف و مسیرهای فعال پروژه تطبیق داده شود. پیکربندی memory_limit، max_execution_time، upload_max_filesize، post_max_size، session cookie flags و تنظیمات وب‌سرور هنوز به‌صورت یک manifest واحد ثبت نشده‌اند.

## 4) ثبت خطا و مشاهده‌پذیری

الگوی فعلی logging عمدتاً بر `error_log()` و خروجی CLI متکی است:
- bootstrap خطای اتصال دیتابیس و تنظیم timezone را ثبت می‌کند.
- tenant settings خطاهای مهاجرت تنظیمات legacy را ثبت می‌کند.
- ماژول‌های Instagram و انتشار خطاهای سرویس بیرونی/تاریخچه را log می‌کنند.
- worker نتیجه هر job را در stdout چاپ می‌کند و خطای کلی را در stderr می‌نویسد.
- پوشه `storage/logs/` در repository فقط placeholder دارد؛ logger مرکزی با rotation، سطح‌بندی، retention یا correlation ID در مسیرهای بررسی‌شده شناسایی نشد.

**الزامات عملیاتی پیشنهادی:**
1. مسیر log خارج از web root یا با deny صریح و permission محدود باشد.
2. کلید API، رمز عبور، Authorization header، متن کامل token و داده شخصی در log ثبت نشود.
3. برای هر درخواست/job شناسه پیگیری، زمان شروع/پایان، نتیجه، نام عملیات و شناسه غیرمحرمانه tenant ثبت شود.
4. logهای PHP، وب‌سرور، دیتابیس، worker و سرویس‌های بیرونی جداگانه قابل بررسی باشند.
5. rotation، سقف فضا، retention و هشدار خطا تعریف شود.
6. خطای کاربر با پیام امن و قابل فهم پاسخ داده شود؛ جزئیات exception فقط در log محافظت‌شده بماند.

در حال حاضر وجود `storage/logs/` به معنی استفاده فعال و کامل از آن نیست. محل واقعی `error_log` تابع تنظیم PHP/web server است و باید در محیط نصب بررسی شود.

## 5) نگهداری credential و کلیدها

- secrets سراسری با AES-256-GCM و کلید `storage/private/.system-secrets-key` رمز می‌شوند.
- تنظیمات اتصال هر کاربر با کلید مستقل در `storage/private/user_<id>/.encryption-key` رمز می‌شوند.
- تنظیمات رمزنگاری‌شده در JSON مرکزی storage نگهداری می‌شوند؛ فایل‌های legacy نیز مسیر مهاجرت دارند.
- `config/google-search-console.php` ابتدا secret store را می‌خواند و در نبود مقدار، از environment fallback استفاده می‌کند.
- کلید رمزنگاری و فایل ciphertext باید در backup سازگار با هم حفظ شوند؛ از دست رفتن key می‌تواند بازیابی داده رمز‌شده را ناممکن کند.
- مجوز پوشه/فایل در کد با chmod محدود تنظیم می‌شود، اما رفتار واقعی permission به سیستم‌عامل، مالک process، umask و filesystem وابسته است.
- فایل‌های `.htaccess` در بعضی مسیرهای خصوصی ایجاد می‌شوند؛ این حفاظت فقط در Apache با پیکربندی سازگار اثر دارد و برای Nginx یا تنظیمات متفاوت کافی نیست.

هرگز کلید رمزنگاری، فایل تنظیمات رمز‌شده، backup یا log را در Git commit نکنید. برای انتقال سرور، برنامه بازیابی کلیدها را قبل از مهاجرت آزمایش کنید.

## 6) وابستگی‌های بیرونی و رفتار شکست

| سرویس/مقصد | مسیرهای شناخته‌شده | نکته عملیاتی |
|---|---|---|
| OpenAI | AIProviderها و تولید caption | API key لازم است؛ خطای اتصال می‌تواند تولید/کار را متوقف کند |
| WordPress REST API | ArticlePublisher، تنظیمات و همگام‌سازی پست | از credential همان tenant استفاده می‌شود؛ انتشار مقاله می‌تواند عمومی باشد |
| Chirpie | Instagram media و post API | عملیات publish با `draft=false` انتشار واقعی است |
| Google OAuth / Search Console | GSC config و گزارش‌ها | redirect URI و OAuth credentials باید با محیط و دامنه هماهنگ باشند |
| DuckDuckGo HTML | ExternalLinkResearch | جست‌وجوی اختیاری؛ در صورت شکست باید جریان مقاله ادامه‌پذیر باشد |
| Wikipedia API | ExternalLinkResearch | جست‌وجوی منبع کمکی؛ خطاها در آن مسیر نادیده گرفته می‌شوند |
| Telegram / Bale / Rubika | publish_messengers و تنظیمات tenant/system | تست یا ارسال می‌تواند پیام واقعی ایجاد کند؛ فقط با حساب آزمایشی اجرا شود |

برای هر سرویس:
- timeout و TLS verification را حفظ کنید.
- status code و ساختار پاسخ را بررسی کنید؛ HTTP 2xx به‌تنهایی تضمین‌کننده نتیجه تجاری نیست.
- عملیات غیر idempotent مانند publish را با retry کورکورانه تکرار نکنید.
- partial success را در UI و history ثبت کنید؛ شکست یک مرحله نباید موفقیت مرحله دیگر را پنهان کند.
- URLهای دریافتی از کاربر یا سرویس خارجی را بدون اعتبارسنجی به سرور ندهید؛ محدودیت host، scheme و redirect را در هر مسیر جداگانه بازبینی کنید.
- اطلاعات اتصال را از tenant صحیح بخوانید و هرگز credential کاربر دیگر را fallback نکنید.

## 7) چک‌لیست آماده‌سازی محیط

- [ ] نسخه PHP و نسخه MariaDB/MySQL مطابق نسخه هدف تثبیت شوند.
- [ ] افزونه‌های PDO MySQL، cURL، OpenSSL، Fileinfo، GD و mbstring بررسی شوند.
- [ ] timezone PHP و دیتابیس روی Tehran و offset مورد انتظار تطبیق داده شوند.
- [ ] credential دیتابیس از repository خارج و مجوز دسترسی محدود شود.
- [ ] `APP_ENV` و تنظیمات خطای production بازطراحی و تأیید شوند.
- [ ] document root فقط به فایل‌های لازم وب دسترسی بدهد؛ storage/private، logs، backup، config و فایل‌های داخلی از HTTP مسدود شوند.
- [ ] برای Apache و Nginx قواعد محافظت storage جداگانه بررسی شوند.
- [ ] مالکیت و permission پوشه‌های storage/json، storage/private، storage/cache و logs بررسی شود.
- [ ] کلیدها و ciphertext با هم backup و در محیط جداگانه restore آزمایش شوند.
- [ ] log destination، rotation، retention و alert تعریف شوند.
- [ ] endpointهای خارجی با credential آزمایشی و محدودیت نرخ تست شوند.
- [ ] worker فقط از CLI و با queue/handlerهای تأییدشده اجرا شود.
- [ ] cron/scheduler قبل از فعال‌سازی مستند، قفل و پایش شود.
- [ ] تست انتشار WordPress/Instagram/پیام‌رسان فقط در staging و با تأیید مالک انجام شود.
- [ ] پس از استقرار، smoke test ورود، دسترسی نقش‌ها، ذخیره تنظیمات، خواندن فایل خصوصی و گزارش خطا اجرا شود.

## 8) وضعیت بررسی

- این سند از خواندن ایستای فایل‌های bootstrap، database، secret_store، tenant_settings، config، worker و چند integration endpoint تهیه شده است.
- هیچ اتصال به دیتابیس، API خارجی، سرویس WordPress یا حساب اجتماعی برقرار نشده است.
- هیچ worker، cron، backup/restore یا استقرار واقعی اجرا نشده است.
- نسخه PHP واقعی سرور، تنظیمات وب‌سرور، permissionها، مقصد error log و scheduler میزبان از repository قابل اثبات نیستند و باید در محیط مقصد بررسی شوند.

## 9) مرز دسترسی HTTP در ریشه پروژه

ممیزی ایستای قواعد دسترسی نشان داد:
- `.htaccess` ریشه فقط `Options -Indexes` و سه هدر امنیتی را تنظیم می‌کند؛ قاعده عمومی برای منع دسترسی HTTP به `config/`، `app/`، `documents/` و `tests/` در آن وجود ندارد.
- `storage/.htaccess` و `storage/json/.htaccess` دسترسی را deny می‌کنند؛ اما `user_uploads/.htaccess` فقط directory listing را غیرفعال می‌کند و دسترسی مستقیم به فایل‌های دارای URL را منع نمی‌کند. نام‌گذاری این پوشه به‌عنوان داده خصوصی در `.gitignore` به‌تنهایی حفاظت HTTP ایجاد نمی‌کند.
- فایل‌های Markdown مستندات و handover در `documents/` قواعد منع دسترسی اختصاصی ندارند؛ در Apache با تنظیم معمول، ممکن است محتوای آن‌ها مستقیماً قابل دریافت باشد و جزئیات معماری/یادداشت‌های داخلی را افشا کنند.
- فایل‌های PHP داخل `config/` و `app/` با PHP handler سالم معمولاً اجرا می‌شوند، نه اینکه source نمایش داده شود؛ اما مخزن قاعده دفاعی برای منع دسترسی مستقیم به این مسیرها ندارد. اگر PHP handler یا تنظیمات سرور اشتباه باشد، احتمال افشای source/config جدی‌تر می‌شود.
- `config/database.php` فعلی فقط default محلی با user=root و password خالی دارد و کامنت آن را صرفاً local معرفی می‌کند؛ این مقدار نباید در production استفاده شود. `config/google-search-console.php` secrets را از secret store یا environment می‌خواند.
- فایل‌های `.htaccess` فقط در Apache و در صورت مجاز بودن override اثر دارند. هیچ پیکربندی Nginx یا تنظیم document-root در repository پیدا نشد؛ بنابراین وضعیت واقعی سرور از این بررسی قابل اثبات نیست.

### اقدام پیشنهادی

Document root را به یک پوشه public اختصاصی محدود کنید یا دست‌کم دسترسی HTTP به مسیرهای داخلی، dotfiles، اسناد داخلی، config، app، tests، backup و فایل‌های غیررسانه‌ای user_uploads را صریحاً deny کنید. اگر برخی رسانه‌های user_uploads عمداً عمومی‌اند، آن‌ها را در مسیر public جداگانه با policy روشن نگه دارید و manifest/JSON/متادیتا را از HTTP مسدود کنید. برای Nginx قواعد معادل server-level لازم است؛ به `.htaccess` تکیه نکنید.

این نتیجه فقط از قواعد tracked و ساختار مخزن به دست آمده است؛ هیچ درخواست HTTP، آزمون مستقیم URL، بررسی PHP handler، Apache AllowOverride، Nginx یا پیکربندی هاست انجام نشده است.
## 10) پوشش اشیای دیتابیس در بکاپ SQL

بازبینی `backup.php` نشان داد dump دیتابیس با `SHOW FULL TABLES` جدول‌ها و Viewها را فهرست می‌کند و سپس `SHOW CREATE TABLE`، `SHOW CREATE VIEW` و `SHOW TRIGGERS` را خروجی می‌گیرد. در مسیر بررسی‌شده هیچ inventory یا دستور `SHOW CREATE` برای Stored Procedure، Stored Function یا Event Scheduler دیده نشد.

در نتیجه عنوان «بکاپ کامل» از نظر اشیای دیتابیس تضمین‌شده نیست: اگر دیتابیس از routine یا event استفاده کند، این اشیا در فایل SQL تولیدشده بازسازی نمی‌شوند. در مخزن شواهدی از وابستگی فعلی برنامه به routine/event پیدا نشد؛ بنابراین اثر عملی روی نصب کنونی نامعلوم است، اما برای انتقال دیتابیس یا restore عمومی یک شکاف پوشش محسوب می‌شود.

پیشنهاد: پیش از ادعای full restore، فهرست اشیای پشتیبانی‌شده صریح شود؛ در صورت نیاز routineها با `SHOW PROCEDURE STATUS`/`SHOW FUNCTION STATUS` و تعریف دقیق هر شیء و eventها با `SHOW EVENTS` و `SHOW CREATE EVENT` خروجی گرفته شوند. مجوزهای لازم برای خواندن تعریف‌ها، SQL SECURITY/DEFINER، ترتیب restore و فعال بودن event_scheduler در مقصد نیز باید بررسی شود. یک restore آزمایشی در دیتابیس جداگانه باید وجود و اجرای مورد انتظار این اشیا را تأیید کند.

این finding از بررسی ایستای کد است؛ وجود routine یا event در دیتابیس واقعی، موفقیت dump یا restore آزمایش نشده است.