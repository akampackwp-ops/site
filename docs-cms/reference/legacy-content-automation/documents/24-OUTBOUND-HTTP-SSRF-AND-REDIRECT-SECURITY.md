# امنیت ارتباطات خروجی، SSRF و کنترل مقصدهای شبکه

> این سند ممیزی ایستای کد شاخه `main` است. درخواست‌های cURL و مسیرهای دریافت URL بررسی شده‌اند؛ هیچ درخواست شبکه، انتشار، OAuth یا تست نفوذ انجام نشده است. مواردی که به redirect یا DNS وابسته‌اند باید در staging تأیید شوند.

## 1) مهم‌ترین ریسک: redirect در دریافت sitemap و صفحات سایت

در `gsc-report.php` تابع `gsc_sitemap_urls()` ابتدا host فایل sitemap را با host سایت مقایسه می‌کند، اما سپس cURL را با `CURLOPT_FOLLOWLOCATION => true` اجرا می‌کند. مقصد redirect نهایی دوباره با host مجاز تطبیق داده نمی‌شود.

همین الگو در `gsc_page_titles()` نیز وجود دارد: URLهای اولیه از فهرست صفحات همان سایت می‌آیند، ولی redirect دنبال می‌شود و مقصد نهایی کنترل نمی‌شود.

**پیامد احتمالی:** اگر یک sitemap یا صفحه مجاز به URL دیگری redirect کند، سرور برنامه ممکن است به مقصدی خارج از دامنه تأییدشده درخواست بفرستد. این الگو می‌تواند سطح حمله SSRF را ایجاد کند؛ از جمله تلاش برای دسترسی به IPهای خصوصی یا سرویس‌های داخلی، بسته به شبکه و تنظیمات سرور.

**اصلاح پیشنهادی:**
- redirect خودکار را خاموش کنید.
- هر پاسخ 3xx را جداگانه بررسی کنید.
- مقصد Location را resolve و اعتبارسنجی کنید: فقط HTTP/HTTPS، host مجاز، port مجاز و IP عمومی.
- پس از هر redirect تمام کنترل‌ها را از ابتدا تکرار کنید.
- DNS را در زمان اتصال کنترل کنید و اتصال به loopback، private، link-local، multicast و آدرس‌های رزروشده را رد کنید.
- تعداد redirect و کل زمان/حجم دریافت را محدود کنید.
- برای sitemapهای معتبر که به CDN یا host دیگری redirect می‌شوند، allowlist روشن و قابل‌مدیریت تعریف کنید؛ نه پذیرش خودکار هر host.

## 2) WordPress REST و ارسال Authorization همراه redirect

در `modules/wordpress_publishing/services/ArticlePublisher.php` تابع `curl()` از `CURLOPT_FOLLOWLOCATION => true` و حداکثر پنج redirect استفاده می‌کند. درخواست REST شامل Basic Authorization است.

دامنه WordPress از تنظیمات tenant خوانده می‌شود؛ اما اعتبارسنجی سخت‌گیرانه scheme/host/IP برای `wp_site_url` در همین کلاس مشاهده نشد. علاوه بر آن، redirect مقصد در هر مرحله کنترل برنامه‌ای نمی‌شود.

**اقدام پیشنهادی:**
- هنگام ذخیره اتصال WordPress فقط URL معتبر HTTPS را بپذیرید؛ HTTP صرفاً در محیط توسعه محلی و با سیاست صریح مجاز باشد.
- host و port را اعتبارسنجی کنید و مقصدهای private را در production رد کنید، مگر نصب داخلی با allowlist مدیریتی.
- redirect خودکار را خاموش کنید؛ در صورت نیاز فقط redirectهای همان origin را بپذیرید.
- در redirect به origin متفاوت، درخواست را متوقف کنید و هیچ credentialای را ارسال نکنید.
- timeout اتصال و کل درخواست، حداکثر پاسخ، TLS verification و ثبت امن خطا را یکپارچه کنید.

این بررسی ثابت نمی‌کند که libcurl در همه نسخه‌ها header محرمانه را به مقصد متفاوت می‌فرستد؛ رفتار باید با نسخه واقعی libcurl و تست کنترل‌شده تأیید شود. با این حال، ارسال credential به URL دارای redirect بدون کنترل مقصد، طراحی پرریسکی است.

## 3) اعتبارسنجی URL در ExternalLinkResearch

در `modules/wordpress_publishing/services/ExternalLinkResearch.php`:
- درخواست‌های جست‌وجو فقط به DuckDuckGo و Wikipedia ارسال می‌شوند.
- URLهای برگشتی به HTTP/HTTPS محدود می‌شوند.
- localhost، 127.0.0.1 و ::1 رد می‌شوند.
- لینک نهایی فقط در صورت حضور دامنه در allowlist منابع مورد اعتماد نگه داشته می‌شود.
- redirect در درخواست‌های جست‌وجو دنبال نمی‌شود.

این کنترل‌ها برای فیلتر لینک خروجی مفیدند، اما تابع `isSafeExternalUrl()` همه IPهای خصوصی، link-local، IPv4-mapped IPv6 و شکل‌های عددی جایگزین IP را صریحاً رد نمی‌کند. دامنه مورد اعتماد نیز می‌تواند به IP نامعتبر resolve شود. چون URLهای جست‌وجو در این کلاس مستقیماً fetch نمی‌شوند، ریسک SSRF مستقیم در این مسیر از دریافت sitemap کمتر است؛ ولی allowlist لینک به‌تنهایی تضمین‌کننده سلامت مقصد برای کاربر نهایی نیست.

## 4) دریافت تصویر از WordPress

در `modules/instagram_connect/generate_image.php`:
- scheme به HTTP/HTTPS محدود شده است.
- host تصویر باید دقیقاً با host اتصال WordPress یکسان باشد.
- redirect غیرفعال است.
- TLS verification فعال است.
- پاسخ به‌عنوان تصویر پردازش می‌شود.

این کنترل از چند مسیر دیگر قوی‌تر است. موارد تکمیلی:
- در production HTTPS اجباری شود.
- IP resolve شده و port نیز کنترل شوند.
- حجم پاسخ پیش از نگهداری کامل محدود شود؛ بررسی طول رشته پس از دریافت کامل، از مصرف حافظه جلوگیری نمی‌کند.
- ابعاد، MIME واقعی، فرمت decoder و محدودیت decompression بررسی شوند.
- برای جلوگیری از DNS rebinding، بررسی IP باید با آدرس اتصال واقعی هماهنگ باشد.

## 5) Google API و OpenAI

در فایل‌های `ga4-report.php`، `gsc-report.php` و `modules/dashboard/services/OpenAIProvider.php` مقصدهای API ثابت و HTTPS هستند. این روش از دریافت URL دلخواه کاربر امن‌تر است.

موارد قابل بهبود:
- timeout اتصال در همه درخواست‌ها یکسان و صریح نیست.
- بعضی مسیرها خطای cURL را فقط از روی HTTP status تشخیص می‌دهند.
- در بعضی مسیرها سقف اندازه response body مشخص نشده است.
- retry باید فقط برای خطاهای موقت و عملیات idempotent انجام شود؛ تکرار درخواست انتشار یا ارسال پیام می‌تواند اثر خارجی تکراری بسازد.
- متن خطای سرویس خارجی باید پیش از نمایش به کاربر پاک‌سازی شود و نباید token، header یا اطلاعات محرمانه را افشا کند.

## 6) سیاست پیشنهادی خروجی شبکه

برای هر قابلیت شبکه‌ای، یک قرارداد مشترک تعریف شود:

| کنترل | الزام |
|---|---|
| مقصد | host و scheme مشخص و allowlist‌شده |
| DNS/IP | رد loopback، private، link-local، multicast و reserved در production |
| Redirect | خاموش به‌صورت پیش‌فرض؛ اعتبارسنجی مجدد هر hop |
| TLS | فعال بودن peer و hostname verification |
| زمان | connect timeout و total timeout مستقل |
| اندازه | سقف response و upload قبل از مصرف حافظه |
| روش | فقط HTTP method موردنیاز |
| Credential | فقط برای origin مجاز؛ هرگز در redirect خارجی |
| Retry | محدود، با backoff و فقط برای عملیات امن/idempotent |
| Logging | ثبت host/status/request ID؛ حذف token، password و payload حساس |
| هزینه | سقف درخواست، concurrency و مصرف هر tenant |

بهتر است این قواعد در یک HTTP client مرکزی پیاده شوند تا هر ماژول cURL optionهای امنیتی مستقل و متفاوت نسازد.

## 7) ماتریس اولویت اصلاح

| اولویت | محل | کار |
|---|---|---|
| P0 | `gsc-report.php` sitemap | توقف redirect آزاد و اعتبارسنجی مقصد نهایی |
| P0 | `gsc-report.php` page titles | کنترل redirect و IP برای URLهای صفحات |
| P1 | `ArticlePublisher.php` | اعتبارسنجی URL اتصال و redirect امن برای Basic Auth |
| P1 | همه cURLها | کنترل خطا، timeout اتصال، سقف پاسخ و TLS |
| P1 | ورودی اتصال WordPress | HTTPS و allowlist host/port/IP |
| P2 | `ExternalLinkResearch.php` | تکمیل رد IPهای خصوصی و دامنه‌های resolveشده به IP غیرعمومی |
| P2 | لایه HTTP مشترک | ساخت client واحد با policy و تست خودکار |
| P2 | انتشارها و پیام‌رسان‌ها | idempotency key یا ثبت وضعیت برای جلوگیری از ارسال تکراری |

## 8) تست‌های امنیتی موردنیاز

- [ ] sitemap با redirect به host دیگر باید رد شود.
- [ ] redirect به 127.0.0.1، ::1، RFC1918، link-local و IPهای رزروشده باید رد شود.
- [ ] redirect زنجیره‌ای و loop باید با خطای کنترل‌شده متوقف شود.
- [ ] DNS hostname که به IP خصوصی resolve می‌شود باید رد شود.
- [ ] redirect WordPress به origin دیگر نباید Authorization را منتقل کند.
- [ ] پاسخ بسیار بزرگ یا بسیار کند باید قبل از اتمام منابع با سقف مشخص متوقف شود.
- [ ] قطع ارتباط و TLS نامعتبر باید بدون افشای جزئیات محرمانه مدیریت شود.
- [ ] retry عملیات انتشار نباید پست یا پیام تکراری ایجاد کند.
- [ ] تست‌ها در محیط mock/staging انجام شوند؛ هرگز با endpoint داخلی production آزمایش نشوند.

## 9) محدوده اطمینان

وجود redirect خودکار در دریافت sitemap، عنوان صفحات و WordPress REST از کد قطعی است. بهره‌برداری عملی به کنترل ورودی‌ها، DNS، شبکه میزبان و نسخه cURL وابسته است و در این مرحله اثبات نشده است. این سند فقط مستندسازی است و هیچ رفتار شبکه‌ای یا انتشار واقعی را تغییر نمی‌دهد.

## الحاقیه وضعیت اصلاحات ارتباطات خروجی

- `modules/instagram_connect/generate_image.php`: دریافت تصویر فقط از HTTPS روی host متصل WordPress و پورت استاندارد پذیرفته می‌شود؛ redirect خاموش است؛ DNS به IPv4 عمومی resolve و مقصد با `CURLOPT_RESOLVE` pin می‌شود تا DNS rebinding بین بررسی و اتصال محدود شود. سقف پاسخ cURL نیز تنظیم شده است.
- `gsc-report.php`: دریافت sitemap و عنوان صفحات دیگر redirect را دنبال نمی‌کند؛ host، scheme، پورت و IP عمومی پیش از اتصال بررسی می‌شوند و اتصال IPv4 به IP بررسی‌شده pin می‌شود. سقف اندازه پاسخ نیز تعیین شده است.
- `modules/wordpress_publishing/services/ArticlePublisher.php`: redirect خودکار WordPress REST خاموش شده تا درخواست حاوی Basic Authorization به مقصد redirect‌شده منتقل نشود؛ TLS verification و محدودیت پروتکل‌ها صریح شده‌اند.
- `ArticlePublisher`: مبدأ WordPress اعتبارسنجی می‌شود؛ در production HTTPS و پورت استاندارد الزامی است؛ DNSهای A/AAAA عمومی بررسی و IP مقصد برای هر درخواست pin می‌شود؛ مقصدهای private/reserved رد می‌شوند. localhost برای توسعه XAMPP حفظ شده است.
- sitemapهای gzip با سقف ۱۰ مگابایت هنگام decompression باز می‌شوند تا خطر gzip bomb محدود شود.
- این اصلاحات با lint خودکار PHP بررسی می‌شوند؛ تست شبکه و staging هنوز اجرا نشده است.

## Google Trends

- درخواست‌های Google Trends به HTTPS محدود شده‌اند و redirect خودکار غیرفعال است تا مقصد پاسخ redirect‌شده به‌صورت ناخواسته درخواست نشود.
- پاسخ هر درخواست حداکثر ۵ مگابایت است؛ اعتبارسنجی TLS و hostname فعال است.
- فایل cookie موقت نشست در صورت موفقیت با مجوز محدود `0600` نگهداری و در shutdown حذف می‌شود.
- تست رگرسیون ایستا این محدودیت‌ها را بررسی می‌کند. رفتار واقعی سرویس Google و سازگاری آن در محیط عملیاتی همچنان نیازمند آزمون staging است.

## دریافت تصاویر و آپلود پیام‌رسان‌ها

- URL تصویر مقاله پیش از دریافت از نظر scheme، پورت، credential و DNS بررسی می‌شود؛ IPهای خصوصی/رزروشده رد و IPهای عمومی DNS برای جلوگیری از DNS rebinding pin می‌شوند.
- redirect دریافت تصویر غیرفعال، پروتکل‌ها به HTTP/HTTPS محدود و سقف پاسخ ۱۵ مگابایت اعمال شده است؛ محتوای دریافتی باید تصویر معتبر JPEG/PNG/GIF/WebP باشد.
- URL آپلود بازگشتی از Rubika نیز فقط HTTPS، با DNS عمومی pin‌شده، بدون redirect و با سقف پاسخ ۱۶ مگابایت پذیرفته می‌شود.
- این کنترل‌ها در تست رگرسیون ایستا پوشش داده شده‌اند؛ آزمون عملی با پاسخ‌های واقعی provider و محیط staging هنوز انجام نشده است.

## Taxonomy WordPress REST client

- مبدأ WordPress در سازنده `TaxonomyAssigner` اعتبارسنجی می‌شود؛ محیط عملیاتی به HTTPS/443 محدود است و localhost برای توسعه محلی حفظ شده است.
- مقصد هر درخواست REST باید دقیقاً با host/scheme/port تنظیم‌شده برابر باشد؛ DNS عمومی A/AAAA بررسی و pin می‌شود و IP خصوصی/رزروشده رد می‌شود.
- redirect غیرفعال، TLS verification فعال و حجم پاسخ به ۸ مگابایت محدود شده است.
- تست رگرسیون ایستا این guardها را کنترل می‌کند؛ آزمون شبکه‌ای و WordPress staging هنوز لازم است.

## GA4 page-title fetcher

- URL صفحه‌ها پیش از درخواست باید با host/scheme/port سایت متصل‌شده یکسان باشد؛ localhost و دامنه‌های local رد می‌شوند.
- DNS A بررسی و IP عمومی pin می‌شود تا DNS rebinding به مقصد خصوصی امکان‌پذیر نباشد.
- redirect غیرفعال، TLS verification فعال و حجم HTML هر صفحه به ۲ مگابایت محدود شده است.
- تست رگرسیون ایستا این محدودیت‌ها را پوشش می‌دهد؛ آزمون عملی با DNS و سایت‌های واقعی در staging لازم است.

## ExternalLinkResearch outbound request limits

- جست‌وجوی DuckDuckGo و Wikipedia فقط از HTTPS استفاده می‌کند؛ redirect خودکار غیرفعال است.
- بررسی گواهی TLS و hostname صریح است و اندازه پاسخ هر درخواست به ۲ مگابایت محدود شده است.
- تست رگرسیون ایستا وجود این محدودیت‌ها را کنترل می‌کند.
- این تغییر، DNS مقصدهای ثابت جست‌وجو را pin نمی‌کند؛ در صورت تغییر endpointها یا ورود دامنه قابل‌کنترل از بیرون، بررسی DNS و allowlist مقصد باید پیش از درخواست اضافه شود. آزمون شبکه‌ای/staging انجام نشده است.

## Instagram linked publishing WordPress requests

- درخواست‌های این endpoint فقط به `chirpie.ai` یا origin دقیق ذخیره‌شده برای همان کاربر محدود شده‌اند؛ تطبیق scheme، host و port انجام می‌شود.
- مقصد WordPress در production به HTTPS/443 محدود است؛ DNS A/AAAA باید عمومی باشد و IPهای تأییدشده با `CURLOPT_RESOLVE` pin می‌شوند؛ IPv6 هنگام ساخت entry با قالب براکت‌دار cURL درج می‌شود. localhost برای توسعه محلی استثناست.
- redirect غیرفعال، TLS verification فعال و پاسخ هر درخواست به ۱۶ مگابایت محدود شده است.
- تست رگرسیون ایستا این guardها را بررسی می‌کند. آزمون عملی WordPress staging و سازگاری DNS/IPv6 هنوز انجام نشده است.

## External research provider DNS pinning

- مقصدهای جست‌وجوی خارجی به سه میزبان ثابت DuckDuckGo و Wikipedia محدود شده‌اند؛ URL باید HTTPS باشد.
- پیش از هر درخواست DNS A/AAAA بررسی می‌شود؛ هر IP خصوصی یا رزروشده باعث رد درخواست می‌شود و IPهای عمومی با `CURLOPT_RESOLVE` pin می‌شوند.
- این کنترل در کنار redirect خاموش، TLS verification و سقف پاسخ ۲ مگابایت اجرا می‌شود. تست ایستای regression اضافه شده است؛ دسترسی شبکه‌ای واقعی در staging هنوز آزمایش نشده است.

## بررسی اتصال وردپرس هنگام فعال‌سازی عملیات

`modules/user-management/operation_toggle.php` پیش از ارسال نام کاربری و Application Password به REST API وردپرس، آدرس را به HTTPS/443 محدود می‌کند، URLهای دارای user/pass و میزبان‌های محلی را رد می‌کند، DNS A/AAAA را بررسی و IPهای عمومی را با `CURLOPT_RESOLVE` pin می‌کند. redirect غیرفعال، TLS verification اجباری و پاسخ به ۲ مگابایت محدود است. خطاهای اعتبارسنجی به پیام عمومی تبدیل می‌شوند. تست regression ایستا این guardها را کنترل می‌کند. این محدودیت عمداً اتصال HTTP و localhost را نمی‌پذیرد؛ برای توسعه محلی به تنظیمات مجازسازی صریح و محدود به محیط نیاز است، نه باز کردن عمومی این مسیر.

## درخواست‌های Google API در تحلیل SEO

`modules/seo-check/analyze.php` اکنون مقصد helper مربوط به Search Console را به HTTPS/443 روی `www.googleapis.com` محدود می‌کند؛ redirect خاموش، TLS verification اجباری و پاسخ حداکثر ۵ مگابایت است. درخواست refresh توکن OAuth نیز redirect و پروتکل غیر HTTPS را رد می‌کند، TLS را بررسی و پاسخ را به ۱ مگابایت محدود می‌کند. تست regression ایستا این محدودیت‌ها را کنترل می‌کند.

## سقف واقعی پاسخ در endpointهای تصویر

در endpoint آماده‌سازی تصویر اینستاگرام و endpoint قدیمی تولید تصویر وردپرس، `CURLOPT_MAXFILESIZE` به‌تنهایی کافی نبود؛ زیرا در پاسخ‌های بدون Content-Length ممکن است سقف مورد انتظار را تضمین نکند. هر دو helper اکنون پاسخ را با `CURLOPT_WRITEFUNCTION` به‌صورت جریانی جمع می‌کنند و پیش از افزودن chunk جدید، سقف ۱۰ مگابایت یا ۲۵ مگابایت را کنترل می‌کنند؛ پروتکل درخواست نیز HTTPS-only است. تست regression ایستا این کنترل‌ها را بررسی می‌کند.

## تبادل توکن و فهرست سایت‌های Google OAuth

در `gsc-oauth.php`، درخواست تبادل authorization code و دریافت فهرست Search Console اکنون redirect را غیرفعال می‌کنند، TLS certificate/hostname را بررسی و فقط HTTPS را مجاز می‌دانند. پاسخ‌ها به‌ترتیب با callback جریانی به ۱ و ۲ مگابایت محدود شده‌اند تا پاسخ بدون Content-Length هم نتواند حافظه را نامحدود مصرف کند. تست regression ایستا این guardها را کنترل می‌کند.

## درخواست‌های انتشار متصل اینستاگرام

در `modules/instagram_connect/publish_linked.php` سقف پاسخ ۱۶ مگابایتی اکنون در `CURLOPT_WRITEFUNCTION` و پیش از افزودن هر chunk اعمال می‌شود. کنترل قبلی فقط پس از دریافت کامل پاسخ، اندازه را بررسی می‌کرد و برای پاسخ بدون Content-Length مانع مصرف حافظه نمی‌شد. محدودیت redirect، TLS و کنترل origin وردپرس همچنان برقرار است. تست regression ایستا وجود callback و سقف را بررسی می‌کند.

## تست اتصال OpenAI در پنل مدیریت

در `modules/dashboard/test_connection_web.php` درخواست فهرست مدل‌های OpenAI اکنون فقط HTTPS را می‌پذیرد، redirect را دنبال نمی‌کند، TLS certificate و hostname را بررسی می‌کند و پاسخ را با callback جریانی به ۳ مگابایت محدود می‌کند. این endpoint فقط برای مدیر و با POST/CSRF قابل اجراست. تست regression ایستا این محدودیت‌ها را بررسی می‌کند.


## Linked Instagram: DNS pinning برای Chirpie

درخواست‌های ثابت به `chirpie.ai` نیز مانند مقصد WordPress ابتدا DNS A/AAAA را بررسی می‌کنند؛ تمام IPهای پاسخ باید عمومی باشند و مقصد با `CURLOPT_RESOLVE` pin می‌شود. در نتیجه allowlist نام میزبان به‌تنهایی مجوز اتصال به IP خصوصی یا رزروشده نیست. redirect همچنان غیرفعال و TLS verification فعال است. این کنترل باید در staging با DNS چندآدرسی و IPv6 واقعی آزمایش شود.


## GA4 Google API response limits

در `ga4-report.php` درخواست refresh توکن OAuth به HTTPS محدود شده، redirect را دنبال نمی‌کند، TLS certificate/hostname را بررسی می‌کند و پاسخ را با callback جریانی به ۱ مگابایت محدود می‌کند. درخواست‌های Google Analytics Admin/Data API نیز همین کنترل‌های HTTPS/TLS/redirect را دارند و پاسخ هر درخواست حداکثر ۵ مگابایت است. درخواست‌های هم‌زمان گزارش‌گیری با buffer مستقل برای هر handle اجرا می‌شوند تا پاسخ‌ها با یکدیگر مخلوط نشوند. تست regression ایستا این guardها را بررسی می‌کند؛ آزمون عملی OAuth و API در staging همچنان لازم است.


## Google Search Console report API response limits

در `gsc-report.php` تبادل refresh token به HTTPS محدود شده، redirect را دنبال نمی‌کند، TLS certificate و hostname را بررسی می‌کند و پاسخ را با `CURLOPT_WRITEFUNCTION` به ۱ مگابایت محدود می‌کند. درخواست‌های تکی Search Console نیز HTTPS/TLS و سقف جریانی ۵ مگابایت دارند. درخواست‌های چندگانه گزارش با buffer مستقل برای هر handle و همین سقف ۵ مگابایت اجرا می‌شوند. درخواست‌های دسته‌ای URL Inspection سقف جریانی ۲ مگابایت برای هر پاسخ دارند. این سقف‌ها در callback و پیش از افزودن chunk اعمال می‌شوند؛ `CURLOPT_MAXFILESIZE` نیز به‌عنوان کنترل تکمیلی باقی است. redirect در تمام این مسیرها غیرفعال است. تست regression ایستا این guardها را بررسی می‌کند؛ اعتبارسنجی OAuth، محدودیت quota و رفتار API واقعی باید در staging انجام شود.


همچنین دانلود sitemap در GSC اکنون سقف واقعی جریانی ۱۰ مگابایت دارد و fetch عنوان صفحات به ۱ مگابایت برای هر URL محدود است. این دو مسیر دیگر به `CURLOPT_MAXFILESIZE` یا درخواست Range به‌تنهایی متکی نیستند؛ callback پیش از افزودن هر chunk اندازه را بررسی می‌کند. پاسخ‌های چندگانه عنوان صفحه buffer مستقل دارند.


## OpenAI chat completion provider

در `modules/dashboard/services/OpenAIProvider.php` آدرس پایه فقط به `https://api.openai.com/v1` محدود شده و URL دارای host دیگر، پورت غیر ۴۴۳، credential، query یا fragment پذیرفته نمی‌شود. درخواست‌ها redirect را دنبال نمی‌کنند، TLS certificate و hostname را بررسی می‌کنند و فقط HTTPS مجاز است. پاسخ chat completion با callback جریانی به ۵ مگابایت محدود شده است؛ بنابراین پاسخ بدون Content-Length نیز نمی‌تواند حافظه را نامحدود مصرف کند.


## SEO analysis Google API requests

در `modules/seo-check/analyze.php` بدنه درخواست ورودی به ۲ مگابایت محدود شده است. درخواست‌های Search Console به HTTPS رسمی Google محدودند، redirect را دنبال نمی‌کنند، TLS را بررسی می‌کنند و پاسخ را با callback جریانی به ۵ مگابایت محدود می‌کنند. refresh token نیز همین کنترل‌ها را با سقف ۱ مگابایت دارد. خطاهای endpoint با شناسه پیگیری در log ثبت می‌شوند و جزئیات exception به کاربر نمایش داده نمی‌شود.


## Operations API outbound requests

در `modules/user-management/operations_api.php` بررسی اتصال وردپرس پیش از ارسال Basic Auth، scheme/host/port را اعتبارسنجی می‌کند، IPهای خصوصی و رزروشده را رد می‌کند و DNS عمومی A/AAAA را با `CURLOPT_RESOLVE` pin می‌کند. redirect غیرفعال است، TLS بررسی می‌شود و پاسخ به ۱ مگابایت محدود است. مسیرهای مستقیم OpenAI نیز فقط `https://api.openai.com/v1` را می‌پذیرند؛ درخواست‌های هم‌زمان redirect را دنبال نمی‌کنند، TLS/HTTPS اجباری دارند و هر پاسخ به ۲ مگابایت محدود می‌شود. بدنه هر درخواست حداکثر ۲۰ مگابایت است.

تصاویر ورودی انتخابگر مرجع نیز به ۵۰ فایل و ۱۶ مگابایت مجموع حافظه catalog، ۲ مگابایت برای هر تصویر و ۸ مگابایت مجموع تصویرهای ارسالی در هر درخواست محدود شده‌اند.


## Messaging connection tests and Chirpie account API

در `modules/instagram_connect/index.php` درخواست‌های تست ارسال پیام به Bale، Rubika، Telegram و Gateway و نیز درخواست‌های Chirpie از helper مشترک استفاده می‌کنند. helper فقط hostهای ثابت allowlist را روی HTTPS/443 می‌پذیرد، redirect را دنبال نمی‌کند، TLS را بررسی می‌کند و پاسخ را به‌صورت جریانی محدود می‌کند (۱ مگابایت برای پیام‌رسان‌ها و ۲ مگابایت برای Chirpie). بنابراین پاسخ بزرگ یا redirect به مقصد دیگر باعث انتقال توکن یا Gateway key نمی‌شود.


### محدودکردن استثنای localhost

استثنای توسعه محلی در WordPress REST فقط برای hostهای دقیق `localhost`، `127.0.0.1` و `::1` باقی مانده است؛ زیر‌دامنه‌های `.localhost` دیگر به‌عنوان مقصد محلی قابل‌اعتماد تلقی نمی‌شوند. مسیرهای messenger نیز `.localhost` و `.local` را صریحاً رد می‌کنند. بررسی فعال‌سازی عملیات محتوا فقط HTTPS عمومی را می‌پذیرد.


### Messenger publish API responses

در `publish_messengers.php` helper مشترک درخواست‌های ارسال به Telegram، Bale، Eitaa و Rubika اکنون پاسخ را با `CURLOPT_WRITEFUNCTION` دریافت می‌کند. سقف پیش‌فرض ۱ مگابایت است؛ مسیرهای upload/download که نیاز دارند سقف مشخص خود را دارند و حداکثر ۱۶ مگابایت مجاز است. redirect در همه درخواست‌ها غیرفعال، TLS verification فعال و پروتکل‌ها با scheme مقصد تطبیق داده می‌شوند.


مسیر قدیمی تولید تصویر وردپرس نیز مقصدهای cURL را به HTTPS رسمی `api.openai.com` و `chirpie.ai` روی پورت ۴۴۳ محدود می‌کند و URL دارای credential، query یا fragment را نمی‌پذیرد.


### Instagram Connect provider DNS pinning

درخواست‌های تست و اتصال پیام‌رسان‌ها در `modules/instagram_connect/index.php`، علاوه بر allowlist نام میزبان، پاسخ‌های DNS نوع A و AAAA را بررسی می‌کنند. تمام IPها باید عمومی و غیررزروشده باشند و مقصد با `CURLOPT_RESOLVE` به همان IPهای تأییدشده pin می‌شود؛ IPv6 نیز با قالب براکت‌دار پشتیبانی می‌شود. redirect غیرفعال و TLS verification فعال باقی می‌مانند. این کنترل باید در staging با DNS واقعی سرویس‌ها و میزبان‌های چندآدرسی آزمایش شود.


### IPv6 برای تصویر منبع اینستاگرام

resolver دریافت تصویر منبع اینستاگرام اکنون هر دو رکورد DNS از نوع A و AAAA را بررسی می‌کند؛ تمام IPها باید عمومی باشند و همه آدرس‌ها با `CURLOPT_RESOLVE` pin می‌شوند. آدرس‌های IPv6 با قالب bracket به cURL داده می‌شوند و اجبار IPv4 حذف شده است؛ بنابراین میزبان‌های IPv6-only نیز در صورت داشتن IP عمومی قابل استفاده‌اند.


### GSC sitemap and page-title IPv6 compatibility

تابع `gsc_safe_site_resolve()` اکنون پاسخ‌های DNS نوع A و AAAA را بررسی و همه IPهای عمومی را pin می‌کند. IPهای خصوصی و رزروشده در هر دو خانواده رد می‌شوند؛ IPv6 در قالب صحیح `CURLOPT_RESOLVE` قرار می‌گیرد و محدودیت اجباری IPv4 از درخواست‌های sitemap و page-title حذف شده است. IP literal نیز فقط پس از اعتبارسنجی عمومی پذیرفته می‌شود و بدون DNS override مستقیم استفاده می‌شود.


بدنه JSON درخواست‌های `OpenAIProvider` نیز پیش از ارسال به ۱۰ مگابایت محدود شده است؛ بنابراین هم payload ورودی و هم پاسخ خروجی سقف صریح دارند.


### Instagram shared-image Chirpie upload and image decoding limits

در endpoint آماده‌سازی تصویر مشترک اینستاگرام، مقصد آپلود Chirpie نیز مانند منبع تصویر با بررسی DNS نوع A/AAAA و pin کردن تمام IPهای عمومی در `CURLOPT_RESOLVE` محافظت می‌شود. پیش از decode با GD، ابعاد تصویر با `getimagesizefromstring` بررسی و ابعاد هر ضلع به ۱۲٬۰۰۰ پیکسل و مجموع پیکسل‌ها به ۱۲ میلیون محدود می‌شود تا تصاویر فشرده با ابعاد بسیار بزرگ حافظه را مصرف نکنند. فایل JPEG موقت نیز با مجوز `0600` ساخته/محدود می‌شود.


### GA4 page heading response buffering

دریافت هم‌زمان عنوان صفحات در GA4 نیز به‌جای نگهداری پاسخ کامل در cURL، با `CURLOPT_WRITEFUNCTION` و buffer مستقل برای هر URL انجام می‌شود. سقف streaming برای هر صفحه ۲ مگابایت است؛ redirect غیرفعال، TLS verification و بررسی origin/DNS pinning قبلی حفظ شده‌اند.


### GA4 page-title DNS IPv6 compatibility

resolver دریافت عنوان صفحات GA4 اکنون رکوردهای A و AAAA را بررسی می‌کند، IPهای خصوصی/رزروشده هر دو خانواده را رد می‌کند و IPهای عمومی را با قالب درست IPv4/IPv6 در `CURLOPT_RESOLVE` pin می‌کند. IP literal عمومی نیز پس از اعتبارسنجی مستقیم استفاده می‌شود؛ نرمال‌سازی host براکت IPv6 را برای مقایسه origin حذف می‌کند.


### OpenAI provider request allocation

در `OpenAIProvider` اندازه JSON درخواست پیش از ایجاد handle مربوط به cURL بررسی می‌شود؛ payload بزرگ‌تر از ۱۰ مگابایت پیش از تخصیص منابع شبکه رد می‌شود و در صورت شکست validation، handle باز و رهاشده باقی نمی‌ماند.


### Instagram shared image decoding

فایل تصویر منبع علاوه بر سقف بایت و ابعاد/تعداد پیکسل، از نظر نوع واقعی تصویر نیز بررسی می‌شود؛ فقط JPEG، PNG و WebP برای decode در GD پذیرفته می‌شوند. فرمت‌های دیگر پیش از decode رد می‌شوند تا decoder سطح حمله کوچک‌تری داشته باشد.


برای دریافت sitemap و عنوان صفحات در گزارش Search Console، علاوه بر DNS pinning، redirect خاموش و سقف streaming پاسخ، allowlist پروتکل HTTP/HTTPS و TLS certificate/hostname verification نیز صریحاً روی cURL تنظیم می‌شوند. URLها همچنان باید به host سایت متصل‌شده محدود باشند.


### فایل JPEG موقت در آماده‌سازی تصویر Instagram

پس از تولید JPEG، اندازه فایل موقت پیش از خواندن بررسی می‌شود و خواندن از handle فایل عادی با سقف ۴ مگابایت + یک بایت انجام می‌شود؛ در نتیجه فایل خروجی بزرگ‌تر از سقف پیش از بارگذاری کامل در حافظه رد می‌شود. فایل موقت همچنان با مجوز محدود ساخته و در بلوک `finally` حذف می‌شود.

### محدودیت جریانی پاسخ WordPress REST
- کلاینت انتشار مقاله، پاسخ REST را با `CURLOPT_WRITEFUNCTION` در حین دریافت به ۱۶ مگابایت محدود می‌کند؛ کلاینت taxonomy نیز سقف جریانی ۸ مگابایت دارد. در هر دو مورد `CURLOPT_RETURNTRANSFER` غیرفعال است و در صورت عبور پاسخ از سقف، درخواست ناموفق تلقی می‌شود.
- سقف‌های قبلی `CURLOPT_MAXFILESIZE` حفظ شده‌اند، اما کنترل اصلی اندازه در callback و پیش از افزودن chunk انجام می‌شود. تست رگرسیون ایستا این مسیرها را بررسی می‌کند؛ آزمون provider واقعی و پاسخ‌های بزرگ در staging لازم است.

### محدودیت ورودی تصاویر در WordPress ArticlePublisher
- فایل manifest تصاویر پیش از decode حداکثر ۲ مگابایت خوانده می‌شود. فایل thumbnail ذخیره‌شده باید WebP معتبر، حداکثر ۸۰۰ کیلوبایت، حداکثر ۲۰۰۰ پیکسل در هر ضلع و حداکثر ۴ مگاپیکسل باشد؛ سپس به GD داده می‌شود.
- این کنترل از خواندن بی‌سقف manifest و decode تصاویر غیرمنتظره/بزرگ جلوگیری می‌کند. تست رگرسیون ایستا اضافه شده است؛ آزمون حافظه GD و فایل‌های خراب در staging لازم است.

### محدودیت ورودی و تصویر در انتشار پیام‌رسان‌ها
- فیلدهای عنوان و URLهای مقاله/تصویر باید رشته باشند؛ عنوان حداکثر ۵۰۰ نویسه و هر URL حداکثر ۲۰۴۸ بایت است.
- تصویر دریافتی علاوه بر سقف ۱۵ مگابایت و بررسی MIME، حداکثر ۶۰۰۰ پیکسل در هر ضلع و ۲۵ مگاپیکسل در مجموع دارد.
- فایل موقت فقط پس از نوشتن کامل بایت‌ها و اعمال مجوز `0600` قابل استفاده برای ارسال است.
- تست رگرسیون ایستا وجود این محدودیت‌ها را کنترل می‌کند؛ سازگاری عملی با فایل‌های واقعی و API پیام‌رسان‌ها باید در staging تأیید شود.


### اعتبارسنجی مقصد WordPress در فعال‌سازی عملیات محتوا

در `modules/user-management/operations_api.php` تابع `ops_wordpress_target()` برای بررسی اتصال هنگام فعال‌سازی عملیات، URL را محدود می‌کند:

- فقط scheme برابر HTTPS و پورت ۴۴۳ پذیرفته می‌شود؛ userinfo، query و fragment رد می‌شوند.
- localhost، دامنه‌های `.localhost` و `.local` و IPهای خصوصی/رزروشده رد می‌شوند.
- برای hostname، رکوردهای A و AAAA بررسی می‌شوند؛ وجود حتی یک IP غیرعمومی باعث رد مقصد می‌شود.
- IPهای عمومی resolveشده با `CURLOPT_RESOLVE` به cURL pin می‌شوند؛ redirect خاموش و TLS peer/hostname verification فعال است.
- IP literal نیز فقط پس از اعتبارسنجی عمومی پذیرفته می‌شود.

این کنترل مشخصاً در بررسی اتصال WordPress هنگام فعال‌سازی عملیات دیده شده است؛ آن را به تمام مسیرهای انتشار WordPress یا تمام endpointهای شبکه تعمیم نده. آزمون DNS واقعی، IPv6، proxy و مقصدهای چندآدرسی در staging هنوز لازم است.
