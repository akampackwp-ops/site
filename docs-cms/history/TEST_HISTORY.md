# تاریخچه اجرای آزمون‌ها

این سند فقط نتایج اجراشده و شواهد قابل مشاهده را نگه می‌دارد. وضعیت فعلی کارها در فایل ریشه `Remaining work.md` است. شکست Workflow بدون Steps یا Runner معتبر، به‌معنی شکست تست‌های برنامه نیست؛ اما به‌هیچ‌وجه PASS هم محسوب نمی‌شود.

## ۱۴۰۵/۱۰/۰۱ — اجرای محلی ویندوز

### گزارش 20261222-112742

- PHP lint: 179/179 موفق
- PHP tests: 37/41 موفق؛ 4 شکست
- Node syntax: 4/4 موفق
- Node tests: 4/4 موفق
- نتیجه کلی: FAIL
- چهار دسته تست ناموفق: Content Studio، Google Reports، Content Admin Routes و Media Storage.
- این گزارش روی commit قدیمی‌تر اجرا شده بود و وضعیت کد پس از آن را تأیید نمی‌کند.

### گزارش 20261222-113445

- PHP lint: 179/179 موفق
- PHP tests: 37/41 موفق؛ 4 شکست
- Node syntax: 4/4 موفق
- Node tests: 4/4 موفق
- نتیجه کلی: FAIL
- در بررسی بعدی، چهار اختلاف مشخص شد: رفتار fail-closed صف خراب در Content Studio، بررسی bypass محدودیت زمانی دو درخواست GitHub، شرط `elseif` برای هش معتبر در Content Admin، و انتظار اشتباه Masonry در برابر Grid چهارستونه/دوستونه گالری.
- این گزارش نیز قبل از اصلاحات بعدی است.

## اصلاحات تستی ثبت‌شده پس از گزارش‌ها

در commitهای زیر آزمون‌ها برای تطبیق با رفتار پیاده‌سازی بازبینی شدند:

- Content Studio: آزمون توقف امن صف پس از قرنطینه فایل خراب و امکان ادامه پس از رفع مورد خراب.
- Google Reports: آزمون عبور هر دو درخواست بررسی مخزن/شاخه از محدودیت زمانی.
- Content Admin Routes: آزمون استفاده از هش ارسالی فقط در صورت معتبر بودن آن.
- Media Storage: آزمون Grid چهارستونه دسکتاپ، دوستونه موبایل و پیش‌نمایش ۴:۳ مطابق CSS موجود.

این تغییرات فقط به معنی اصلاح آزمون‌ها هستند؛ تا اجرای موفق پس از آخرین commit، آن‌ها را تأییدشده یا PASS تلقی نکنید.

## GitHub Actions — آخرین وضعیت قابل مشاهده

| Run | Commit | نتیجه | شواهد |
|---|---|---|---|
| 51007445368 | 6cd6260 | failure | جزئیات Steps در پاسخ اتصال موجود نبود |
| 51007452460 | 2083680 | failure | جزئیات Steps در پاسخ اتصال موجود نبود |
| 51007513163 | 5a8701f | failure | اجرای مجدد نیز نتیجه موفق نداد |
| 51007603422 | f5ef419 | failure | Steps و لاگ قابل دریافت نبود |
| 51007603456 | f5ef419 | failure | Steps و لاگ قابل دریافت نبود |
| 51007821236 | 1f1f9da | failure | Job تکمیل شده، اما Steps و logs_url در دسترس نبود |

**نتیجه:** آخرین اجرای Actions که در این بررسی قابل مشاهده بود موفق نشده است؛ ولی چون GitHub اطلاعات مراحل و لاگ را ارائه نکرد، علت شکست را نمی‌توان به تست PHP/Node یا آماده‌سازی Runner نسبت داد. تا دریافت گزارش واقعی، وضعیت تست‌های commitهای جدید نامشخص است.

## بررسی تکمیلی شکست Runner — اجرای 51008176277

برای Job با شناسه `157477496915` پاسخ مستقیم GitHub Actions این موارد را نشان داد:

- `runner_id: 0` و `runner_name: ""`
- `steps: []`
- Job در حدود دو ثانیه پس از شروع با failure بسته شده است.
- endpoint دریافت لاگ، فایل لاگ قابل دانلود برنگرداند (BlobNotFound).
- برای این اجرا Artifact گزارش تست نیز ثبت نشده است.

بنابراین این اجرا **اصلاً به مرحله اجرای PHP یا Node نرسیده**؛ نتیجه آن شکست تست‌های برنامه نیست. علت دقیق تخصیص‌نیافتن Runner از داده‌های فعلی مشخص نیست و نباید آن را به سهمیه حساب یا خطای کد نسبت داد. برای تأیید تست‌ها، اجرای واقعی `run-tests.bat` روی XAMPP ویندوز لازم است. تا آن زمان نتیجه تست‌های commitهای جدید نامشخص است.

## ۱۴۰۵/۱۰/۰۳ — اجرای موفق GitHub Actions روی commit 88f1b4b

آخرین commit بررسی‌شده: `88f1b4b4d77b781bada21d20d58dcc3f77e27069`.

- Windows tests — run `51476055450`: موفق؛ گزارش واقعی artifact با شناسه `17723606404`.
- PHP syntax and tests — run `51476055618`: موفق.
- SEO editor checks — run `51476055452`: موفق.
- PHP lint: **193/193**.
- PHP tests: **44/44**.
- Node syntax: **5/5**.
- Node tests: **5/5**.
- مجموع این اجرای Windows: **تمام 247 بررسی/آزمون ثبت‌شده موفق** (193 lint + 44 PHP tests + 5 Node syntax + 5 Node tests).

این نتیجه فقط تست‌های خودکار روی همین SHA را تأیید می‌کند. تست واقعی MariaDB/MySQL، بازیابی crash، مرورگر و نصب، HTTP/آپلود، سرویس‌های Google و جریان‌های خارجی همچنان جداگانه باز هستند. Artifact قدیمی حاوی گزارش‌های تاریخی قبلی نیز بود؛ بنابراین در تغییر بعدی، Workflow طوری تنظیم شده که فقط پوشه گزارش همان اجرای جاری را بارگذاری کند.

## قواعد گزارش‌دهی از این پس

1. هر گزارش باید به SHA دقیق commit خودش متصل باشد.
2. نتیجه قدیمی پس از تغییر کد، وضعیت commit جدید را نشان نمی‌دهد.
3. PASS فقط وقتی ثبت می‌شود که فرمان‌های تست واقعاً اجرا شده باشند و گزارش کامل همان اجرا موفق باشد.
4. شکست راه‌اندازی Runner از شکست تست‌های برنامه جدا ثبت شود.
5. فایل‌های گزارش و لاگ خام در پوشه گزارش‌های آزمون نگهداری شوند؛ این سند فقط خلاصه و شناسه اجرای آن‌ها را نگه می‌دارد.

## ۱۴۰۵/۱۰/۰۶ — اجرای یکپارچه آزمون‌ها روی commitهای نهایی

### Windows tests — commit `29fcf6f9`

- PHP lint: **۲۱۷/۲۱۷ موفق**
- PHP tests: **۵۳/۵۳ موفق**
- Node syntax: **۳۷/۳۷ موفق**
- Node tests: **۶/۶ موفق**
- Run: [52026767535](https://github.com/akampackwp-ops/site/actions/runs/52026767535)
- نتیجه: تمام بررسی‌های این workflow موفق شدند.

### MariaDB و آزمون‌های گسترش‌یافته — commit `df3fe241`

- MariaDB 10.11: موفق؛ اجرای ارتقا از schema پایه، ثبت ۲۵ migration، بررسی checksumها، اجرای مجدد و بازیابی history پس از قطع شبیه‌سازی‌شده.
- MariaDB 11.4: موفق؛ همان مجموعه بررسی‌ها.
- Run: [52026927112](https://github.com/akampackwp-ops/site/actions/runs/52026927112)
- SEO editor/package، sitemap و locale، public UI، builder/editor JavaScript و آزمون‌های مرورگر Firefox و WebKit: همه Jobها موفق.
- Run: [52026927135](https://github.com/akampackwp-ops/site/actions/runs/52026927135)
- قالب در Chromium، Firefox و WebKit: **۹ ترکیب صفحه/مرورگر موفق**؛ sitemap audit شامل ۱۹ تست موفق.
- Run: [52026927107](https://github.com/akampackwp-ops/site/actions/runs/52026927107)

**جمع‌بندی:** آزمون‌های فوق در SHAهای ذکرشده موفق‌اند. چون اجرای Windows روی `29fcf6f9` و سه اجرای دیگر روی `df3fe241` انجام شده‌اند، این گزارش آن‌ها را یک اجرای واحد روی یک SHA معرفی نمی‌کند. تست زنده XAMPP، خطای HTTP 503، backup/restore واقعی و اتصال سرویس‌های خارجی همچنان با این نتایج تأیید نشده‌اند.

## ۱۴۰۵/۱۰/۰۶ — بازبینی صریح مهاجرت‌های ۰۱۶ تا ۰۱۹

آخرین commit آزمون: `bdbc8854b2423f5a4e4f7217e38e1456952dd53c`.

- آزمون یکپارچه MariaDB 10.11: **۱۵۵ assertion موفق**.
- آزمون یکپارچه MariaDB 11.4: **۱۵۵ assertion موفق**.
- برای مهاجرت‌های ۰۱۶ تا ۰۱۹، نوع و nullable بودن ستون‌های جدید، ترتیب و یکتایی ایندکس‌ها و مقصد و قواعد به‌روزرسانی/حذف کلیدهای خارجی به‌صورت مستقیم از `information_schema` بررسی شد.
- اجرای مجدد و بازیابی history پس از شبیه‌سازی قطع نیز در هر دو نسخه MariaDB موفق بود.
- Run: [52027374089](https://github.com/akampackwp-ops/site/actions/runs/52027374089).
- آزمون قالب: ۹ ترکیب صفحه/مرورگر در Chromium، Firefox و WebKit موفق؛ ۱۹ آزمون sitemap موفق.
- Run: [52027374153](https://github.com/akampackwp-ops/site/actions/runs/52027374153).
- آزمون‌های گسترش‌یافته SEO، رابط عمومی، Firefox، WebKit، Builder و sitemap: همه ۶ Job موفق.
- Run: [52027374046](https://github.com/akampackwp-ops/site/actions/runs/52027374046).

**نتیجه:** مجموعه آزمون‌های مرتبط با commit `bdbc8854` موفق است. این نتیجه هنوز اجرای واقعی نصب/ارتقا روی XAMPP ویندوز، بررسی HTTP 503، بازیابی backup در محیط جداگانه و سرویس‌های خارجی را پوشش نمی‌دهد.



## ۱۴۰۵/۱۰/۰۷ — ممیزی پیوسته سئو، ترجمه و سفارش‌ها روی SHA نهایی کد

Commit بررسی‌شده: `6b92210287344d65d61077585f07df2a16d6f2a8`.

### Windows و مجموعه پایه

- Windows tests — run `52329521826`: موفق.
- PHP lint: **۲۲۰/۲۲۰**.
- PHP tests: **۵۳/۵۳**.
- Node syntax: **۳۷/۳۷**.
- Node tests: **۶/۶**.
- فایل‌های شکست lint، PHP و Node خالی بودند.

### آزمون‌های یکپارچه

- PHP syntax and tests — run `52329521811`: موفق.
- PHP module checks — run `52329521987`: موفق.
- MariaDB migration integration — run `52329521822`: هر دو MariaDB **10.11** و **11.4** موفق.
- Expanded UI and SEO regression suites — run `52329521817`: تمام شش Job موفق؛ شامل SEO/package، رابط عمومی و مرورگر واقعی، sitemap چندزبانه، Firefox، WebKit و Builder/editor.
- آزمون مهاجرت، اعمال ۲۶ migration، اجرای مجدد idempotent، بازیابی تاریخچه پس از قطع و guard ساختار `site_settings` شامل ستون `contact_form_email` را تأیید کرد.

### اصلاحات پذیرفته‌شده در همین زنجیره

- وضعیت برگه با متادیتا، گزارش جاری تصویر شاخص و Alt ارزیابی می‌شود؛ «بررسی‌نشده» دیگر «خوب» محسوب نمی‌شود.
- ذخیره AJAX گزارش سئو، public_id، hash و JSON دقیقِ ذخیره‌شده را به baseline ممیزی بعدی منتقل می‌کند.
- دروازه ترجمه فقط گزارش جاری با score=100، status=clear و findings خالی را می‌پذیرد؛ برای برگه، تصویر شاخص و Alt معتبر نیز لازم است.
- جایگاه زبان‌گزین در HTML سفارشی، داخل nav و بدون بازسازی ساختار اصلی قرار می‌گیرد.
- نسخه assetهای Builder/Preview و assertionهای تست هم‌راستا شدند.
- تبدیل رقم فارسی و عربی در متن نمایشی انگلیسی و محتوای پویا با استثنای ورودی‌ها و متن فنی پوشش داده شد.
- guard مهاجرت ۰۲۶ با ستون جدید `contact_form_email` هماهنگ شد.

این نتایج فقط کد و آزمون‌های CI را تأیید می‌کنند؛ گزارش خصوصی، hash و داده واقعی برگه‌های نصب XAMPP هنوز باید در همان نصب بررسی شوند. آن مورد در `Remaining work.md` باز نگه داشته شده است.


## ۱۴۰۵/۱۰/۰۷ — مرزبندی Outbox و حفظ وضعیت سفارش‌های در حال پردازش

Commit نهایی: `fc354a3532986f009d79b999859e3e78f48164d0`.

### اصلاحات

- بازنشسته‌سازی سفارش ترجمه فقط برای `queued` یا `send_failed` با `local_outbox=true`، فایل Outbox واقعی و معتبر، نبود commit/رکورد remote و نبود فایل تحویل انجام می‌شود.
- وضعیت‌های `pending`، `processing` و `delivery_received` در صورت ناسازگاری میان وضعیت محلی و نبود رکورد remote، به‌جای supersede یا ساخت سفارش تکراری، با خطای امن متوقف می‌شوند.
- به‌روزرسانی سفارش موجود نیز فقط برای صف محلی معتبر و ارسال‌نشده مجاز است؛ Outbox مفقود دیگر به‌صورت حدسی بازسازی و جایگزین نمی‌شود.
- وقتی نسخه قبلی در GitHub در حال پردازش یا تکمیل است، نسخه جدید شناسه سفارش جدا می‌گیرد و وضعیت اصلی همان `pending/processing/completed` باقی می‌ماند؛ شناسه پیگیری نسخه جدید در رکورد محلی ثبت می‌شود.
- مسیر exception و پاک‌سازی Outbox نیز وضعیت remote را به `send_failed` تنزل نمی‌دهد؛ پاک‌سازی ناموفق به‌عنوان کار معوق ثبت می‌شود.
- بازسازی سفارش مرجوعی، وجود زبان‌های موردنیاز و شواهد واقعی replacement را بررسی می‌کند: رکورد remote، تحویل محلی یا Outbox محلی معتبر. برچسب محلی pending/processing به‌تنهایی دلیل فعال‌بودن replacement نیست.

### شواهد GitHub Actions روی یک SHA

| آزمون | Run | نتیجه |
|---|---:|---|
| PHP syntax and tests | `52336660424` | موفق |
| PHP module checks | `52336660176` | موفق |
| Windows tests | `52336660333` | موفق |
| Expanded UI / SEO / multilingual / browsers | `52336660119` | موفق |

گزارش Windows روی همین SHA:
- PHP lint: **۲۲۰/۲۲۰**
- PHP tests: **۵۳/۵۳**
- Node syntax: **۳۷/۳۷**
- Node tests: **۶/۶**

در مجموعه Expanded، آزمون SEO/package، sitemap چندزبانه، رابط عمومی، Builder/editor و مرورگرهای Firefox و WebKit همگی موفق شدند.

آخرین اجرای مستقل MariaDB در SHA `1fc8f3a722b8bcaa9c3f13ebed4571d600074e06` برای MariaDB **10.11** و **11.4** موفق بود. پس از آن هیچ فایل migration یا schema تغییر نکرده است؛ تغییرات بعدی فقط در چرخه سفارش و تست‌های آن بوده‌اند.

**محدودیت باقی‌مانده:** آزمون‌های CI قرارداد و مسیرهای کد را تأیید می‌کنند؛ رفتار با فایل‌های خصوصی و سفارش‌های واقعی نصب XAMPP هنوز به‌عنوان آزمون end-to-end محلی باز است.


## ۱۴۰۵/۱۰/۰۷ — هم‌ترازی امتیاز و یافته‌های Alt تصاویر برگه

Commit نهایی: `59f69a6dd557d5d6fd282e014ca608c2f6ff2242`.

### اصلاح

- شمارنده Alt ناقص در برگه‌ها پیش‌تر تمام تصاویر صفحه‌ساز را می‌شمرد، اما یافته متناظر در امتیاز صفحه فقط برای تصویر شاخص تولید می‌شد؛ بنابراین ممکن بود امتیاز ۱۰۰ و وضعیت «نیاز به اصلاح» هم‌زمان نمایش داده شوند.
- اکنون Alt ناقص تصاویر غیرشاخص برگه با یافته `page_image_alt_missing` وارد امتیاز می‌شود؛ Alt تصویر شاخص همچنان یافته مستقل دارد و دوباره‌شماری نمی‌شود.
- تصاویر داخل HTML سفارشی نیز در جمع‌آوری تصاویر برگه بررسی می‌شوند.
- اعتبارسنجی ذخیره گزارش، تست ویرایشگر و دسته‌بندی سئو با کد یافته جدید هماهنگ شدند.
- تستی اضافه شد که گزارش ظاهراً `clear/100` با `missing_alt_count > 0` را در دسته «خوب» نپذیرد.

### شواهد Actions روی همین SHA

| آزمون | Run | نتیجه |
|---|---:|---|
| PHP syntax and tests | `52337773668` | موفق |
| Windows tests | `52337773666` | موفق |
| SEO editor checks | `52337773662` | موفق |
| Expanded UI / SEO / multilingual / browsers | `52337773489` | موفق |

گزارش Windows:
- PHP lint: **۲۲۰/۲۲۰**
- PHP tests: **۵۳/۵۳**
- Node syntax: **۳۷/۳۷**
- Node tests: **۶/۶**

در مجموعه Expanded هر شش Job موفق شدند؛ از جمله SEO editor/package، Builder، sitemap چندزبانه، رابط عمومی و مرورگرهای Firefox و WebKit.

این اصلاح، علت کدیِ اختلاف امتیاز/دسته‌بندی را برطرف می‌کند؛ مقدار واقعی Alt و گزارش ذخیره‌شده برای دو برگه نصب محلی همچنان باید در XAMPP تأیید شود.


## ۱۴۰۵/۱۰/۰۷ — قفل محدود برای جلوگیری از سفارش جایگزین تکراری

Commit نهایی: `f0a719c58330cbd123e8ebcdf1bb703b447cb0a8`.

در بازسازی سفارش‌های `returned/needs_revision`، بخش lookup و ساخت/به‌روزرسانی سفارش join با همان قفل سراسری سفارش خودکار ترجمه serialize شد. خواندن وضعیت remote و export محتوا خارج از قفل باقی ماند تا زمان نگهداری قفل و اثر آن بر عملیات دیگر حداقل باشد. این کار پنجره رقابت دو refresh هم‌زمان را می‌بندد: درخواست دوم پس از ورود به critical section، سفارش جایگزین ساخته‌شده توسط درخواست اول را می‌بیند و همان را reuse می‌کند.

### شواهد کامل Actions روی همین SHA

| آزمون | Run | نتیجه |
|---|---:|---|
| PHP syntax and tests | `52338481741` | موفق |
| PHP module checks | `52338481764` | موفق |
| Windows tests | `52338481776` | موفق |
| MariaDB migration/runtime/recovery | `52338481769` | موفق؛ MariaDB 10.11 و 11.4 |
| Expanded UI / SEO / multilingual / browsers | `52338481783` | موفق |

گزارش Windows:
- PHP lint: **۲۲۰/۲۲۰**
- PHP tests: **۵۳/۵۳**
- Node syntax: **۳۷/۳۷**
- Node tests: **۶/۶**

تمام Jobهای مجموعه Expanded نیز موفق شدند؛ از جمله SEO/package، sitemap چندزبانه، Builder، رابط عمومی و Firefox/WebKit.

این نتیجه، قفل و قراردادهای مسیر بازسازی را در CI تأیید می‌کند؛ آزمون end-to-end سفارش‌های واقعی و داده خصوصی نصب XAMPP همچنان باز است.


## ۱۴۰۵/۱۰/۰۷ — ابزار تشخیص داده واقعی نصب محلی

Commits:
- `1c83b183368a86b7100654c62f0f5fbf34ab0e20` — ابزار تشخیصی
- `5c94d98a73c99062b3a6ddfdfe7ba53cb6e3047a` — تست قرارداد و parse syntax ابزار

ابزار `Tools/akam/diagnose_seo_multilingual.php` اضافه شد. گزارش محلی آن برای برگه‌های دارای عنوان «فیلم» و «درباره» و شناسه نمونه، hash ردیف SQL و JSON، وضعیت current بودن audit خصوصی، امتیاز/یافته‌ها/metrics، تصویر شاخص و رکورد media، سفارش‌های SEO و ترجمه، وضعیت Outbox/تحویل و تمام شناسه‌های جایگزین را جمع می‌کند. هیچ GitHub API call انجام نمی‌دهد و محتوای برگه یا سفارش را تغییر نمی‌دهد؛ readerهای CMS ممکن است پوشه یا lock خصوصی مفقود را بسازند.

تست اختصاصی ابزار، PHP syntax را با `token_get_all(TOKEN_PARSE)` بررسی می‌کند و وجود مسیرهای داده لازم و نبود توابع ارسال/درون‌ریزی/نوشتن را کنترل می‌کند.

### شواهد آزمون ابزار و نصب ویندوز

روی SHA `5c94d98a73c99062b3a6ddfdfe7ba53cb6e3047a`:
- PHP syntax and tests — run `52339739045`: موفق.
- Windows tests — run `52339739010`: موفق.
- PHP lint: **۲۲۱/۲۲۱**.
- PHP tests: **۵۴/۵۴**.
- Node syntax: **۳۷/۳۷**.
- Node tests: **۶/۶**.

Theme browser tests روی SHA `df30da71` نیز موفق شدند. اجرای Expanded UI روی SHA `5c94d98a` هنگام ثبت این گزارش هنوز در صف GitHub Actions بود؛ آخرین اجرای کامل Expanded UI روی SHA `f0a719c5` موفق بود و پس از آن فقط ابزار تشخیصی/تست آن و مستندات تغییر کرده‌اند.

دستور یک‌باره دریافت ابزار و اجرای آن با PHP XAMPP در `Remaining work.md` قرار دارد. نتیجه واقعی دو برگه و سفارش‌های نصب محلی تا اجرای آن ابزار همچنان تأییدنشده است.


## ۱۴۰۵/۱۰/۰۷ — اصلاح و تأیید نهایی ابزار تشخیص JSON تو در تو

Commits:
- `5dd3714f2f908a30e19742df2d842c5f4266e1c2` — خواندن تصویر شاخص از `document.content.featured_image` مطابق envelope واقعی `cms_content_json_load()`.
- `486b585bac3c285000ba8eec079c9bb396f8a6a1` — افزودن assertion برای مسیر JSON تو در تو.
- `ec5d9734dfa850fd450b3ff2f1342f3d207677c3` — اصلاح escape رشته‌های PHP تست قراردادی.

روی SHA نهایی `ec5d9734dfa850fd450b3ff2f1342f3d207677c3`:
- PHP syntax and tests — run `52342163790`: موفق.
- Windows tests — run `52342163750`: موفق.
- Expanded UI / SEO / multilingual / browsers — run `52342163781`: موفق؛ تمام ۶ Job موفق شدند، شامل Builder/editor JS، SEO/package، sitemap چندزبانه، رابط عمومی و مرورگرهای WebKit و Firefox.
- PHP lint: **۲۲۱/۲۲۱**.
- PHP tests: **۵۴/۵۴**.
- Node syntax: **۳۷/۳۷**.
- Node tests: **۶/۶**.

در بازبینی ابزار مشخص شد `cms_content_json_load()` محتوای اصلی را در `document.content` برمی‌گرداند، نه در سطح envelope. مسیر تصویر شاخص اصلاح شد و تست قرارداد اکنون همین مسیر واقعی را assert می‌کند. یک خطای escaping در خود تست نیز پیش از اجرای نهایی سبز اصلاح شد.

این شواهد، صحت کد و قرارداد ابزار را در CI تأیید می‌کنند؛ داده‌های واقعی برگه‌ها، audit خصوصی و چرخه سفارش‌ها در نصب XAMPP هنوز با اجرای محلی ابزار تأیید نشده‌اند.


## اصلاح تکمیلی مسیر تصویر شاخص ابزار تشخیصی — ۱۴۰۵/۱۰/۰۷

در بازبینی قرارداد واقعی ذخیره محتوا مشخص شد تصویر شاخص در سطح ریشه envelope سند قرار دارد (`document.featured_image`) و فقط داده‌های صفحه‌ساز زیر `document.content` هستند. بنابراین مسیر تو‌در‌توی قبلی اشتباه بود و پیش از استفاده محلی اصلاح شد.

- `9cbefbb5de50070694e665a28ed058edd9c97b98` — اصلاح ابزار به مسیر ریشه سند.
- `d944f7f7babcb4309f2d32e6512e432735c11241` — اصلاح assertion تست برای همان قرارداد واقعی.
- PHP syntax and tests — run `52343301601`: موفق.
- Windows tests — run `52343301610`: موفق.
- Expanded UI / SEO / multilingual / browsers — run `52343301632`: موفق؛ تمام ۶ Job موفق شدند، شامل SEO/package، sitemap چندزبانه، Builder/editor JS، رابط عمومی و مرورگرهای Firefox و WebKit.

مرجع ساختار: `cms_content_json_validate_document()` و `cms_content_admin_validate_featured_image()`؛ دومی مستقیماً `$document['featured_image']` را اعتبارسنجی می‌کند.


## گسترش شواهد Alt تصویر شاخص در ابزار تشخیصی — ۱۴۰۵/۱۰/۰۷

- `3d90463fdb4a061f62a737721af63a1fcf50c476` — خواندن `mime_type` و `alt_text` از رکورد رسانه و گزارش جداگانه آن در کنار Alt ذخیره‌شده در `document.featured_image`؛ اختلاف دو مقدار نیز فقط گزارش می‌شود و تغییری در داده‌ها نمی‌دهد.
- `125bd468ba508c2e86f753d720627c9fd2be8c1e` — افزودن assertion تست برای این دو فیلد تشخیصی.

روی SHA کد `125bd468ba508c2e86f753d720627c9fd2be8c1e`:
- PHP syntax and tests — run `52344175124`: موفق.
- Windows tests — run `52344175181`: موفق.
- Expanded UI / SEO / multilingual / browsers — run `52344175092`: موفق؛ تمام ۶ Job موفق شدند، شامل SEO/package، sitemap چندزبانه، Builder/editor JS، رابط عمومی و Firefox/WebKit.

این ابزار اکنون تصویر شاخص را از جایگاه واقعی آن در ریشه سند می‌خواند، وجود رکورد رسانه و MIME را بررسی می‌کند و Alt سند را در کنار Alt کتابخانه گزارش می‌دهد. هنوز اجرای آن روی داده خصوصی نصب XAMPP انجام نشده و نتایج واقعی صفحات/سفارش‌ها تأیید نشده‌اند.


## آزمون بازیابی ترجمه و تحویل جزئی — ۱۴۰۵/۱۰/۰۷

کد مورد آزمون: f97a0ebe3bdd0f07b616829c6262982d10053507

- MariaDB 10.11 و MariaDB 11.4: هر دو موفق، هرکدام ۲۰۱ assertion در تست یکپارچه migration، ترجمه و recovery.
- Fault-injection شامل شکست staging بسته دوم، شکست publish صفحه دوم، retry همان delivery، جلوگیری از رکورد/segment-memory تکراری، تکمیل job مشترک پس از commit مستقل، شکست job برای shared package ناقص، حفظ header/footer معتبر قبلی و بازیابی job پس از دریافت کامل بود.
- PHP syntax and tests: موفق؛ ۵۴ فایل PHP، صفر شکست.
- Node syntax: ۳۷/۳۷؛ Node tests: ۶/۶.
- PHP module checks: موفق؛ multilingual schema contract برابر ۴۶۸ assertion و translation contract برابر ۳۴۹ assertion.
- Windows tests: موفق.
- Expanded UI/SEO: تمام ۶ job موفق، شامل SEO/package، multilingual sitemap، public UI، JavaScript، Firefox و WebKit.
- Theme browser tests روی کد نزدیک 0faa5295 نیز موفق شد؛ شامل اجرای چندمرورگری Chromium/Firefox/WebKit.

شواهد runها:
- PHP syntax/tests: 52358907692
- PHP module checks: 52358907822
- MariaDB integration: 52358907811
- Windows tests: 52358907869
- Expanded UI/SEO: 52358907826
- Theme browser tests: 52358241373

توجه: این نتایج CI هستند و جای اجرای تشخیصی روی داده خصوصی نصب XAMPP را نمی‌گیرند.

## بازیابی bundle immutable و جداسازی actor سفارش‌های چندزبانه — ۱۴۰۵/۱۰/۰۷

کد مورد آزمون: 0481f70d22ed145cdfb954c3a993f905322a50ea

- PHP tests: ۵۴ موفق / صفر شکست / ۵۴ فایل.
- Node syntax: ۳۷ موفق / صفر شکست؛ Node tests: ۶ موفق / صفر شکست.
- Multilingual schema contract: ۴۷۰ assertion؛ translation contract: ۳۴۹ assertion.
- MariaDB 10.11: ۲۰۱ assertion؛ MariaDB 11.4: ۲۰۱ assertion.
- Order lifecycle fake-transport integration: ۱۳۷ assertion؛ دو locale join برای دو actor متفاوت با بسته یکسان، فقط در محدوده مالک خودشان به‌عنوان پوشش پذیرفته شدند.
- Windows tests موفق.
- Expanded UI/SEO: هر ۶ job موفق، شامل SEO/package، sitemap چندزبانه، public UI، JavaScript، Firefox و WebKit.
- Run IDs: PHP tests 52361456753؛ module checks 52361456891؛ MariaDB 52361456863؛ Windows 52361456784؛ expanded UI/SEO 52361456865.

این runها روی SHA فوق موفق‌اند؛ آزمون یکپارچهٔ کامل چرخه returned/replacement با DB و GitHub fixture واحد هنوز باز است.

## تأیید نهایی fail-closed و actor ownership — ۱۴۰۵/۱۰/۰۷

کد مورد آزمون: f0bd5fc489e6a82273229942b16259d65556319d

- Order lifecycle integration: ۱۳۹ assertion موفق؛ علاوه بر جداسازی دو actor، بازیابی مستقیم bundle از GitHub و رد bundle دست‌کاری‌شده با hash ناسازگار نیز آزمایش شد. مسیر نامعتبر order-state-unverified می‌دهد و سفارش تکراری ایجاد نمی‌کند.
- PHP tests: ۵۴/۵۴؛ Node syntax: ۳۷/۳۷؛ Node tests: ۶/۶.
- Multilingual schema contract: ۴۷۰ assertion؛ translation contract: ۳۴۹ assertion.
- MariaDB 10.11 و 11.4: هرکدام ۲۰۱ assertion.
- Windows tests موفق؛ expanded UI/SEO: هر ۶ job موفق.
- Run IDs: PHP tests 52362230425؛ module checks 52362230549؛ SEO editor 52362230498؛ Windows 52362230409؛ expanded UI/SEO 52362230512. MariaDB runs روی کد معادل تولیدی 52362009291 و هر دو نسخه موفق بودند؛ commitهای بعدی فقط تست lifecycle و مستندات را تکمیل کردند.


## تفکیک آمار تحویل‌های نادیده‌گرفته‌شده از هشدارهای همگام‌سازی — ۱۴۰۵/۱۰/۰۸

کد نهایی مورد آزمون: `31a3b04b695b4ee64e42cd320fb4846bf51e26a8`

- شمار واقعی تحویل‌های کنارگذاشته‌شده از جزئیات هشدارهای تکراری جدا شد؛ اکنون تعداد بر پایهٔ تحویل‌های یکتای نادیده‌گرفته‌شده محاسبه می‌شود، اما جزئیات هشدار فقط موارد `recoverable` و `unknown` را نشان می‌دهد.
- نشانگرهای قدیمی/عمدی و وضعیت‌های terminal در اعلان تکراری مدیریت نمایش داده نمی‌شوند؛ حفاظت immutable سفارش‌های terminal حفظ شده است.
- قراردادهای تست ترجمه برای شمارش مستقل و فیلتر جزئیات به‌روزرسانی شدند.
- PHP module checks — run `52526071836`: موفق.
- PHP syntax and tests — run `52526071693`: موفق.
- SEO editor checks — run `52526071579`: موفق.
- Windows tests — run `52526071546`: موفق؛ PHP lint: ۲۲۱/۲۲۱، PHP tests: ۵۴/۵۴، Node syntax: ۳۷/۳۷، Node tests: ۶/۶.
- Expanded UI/SEO/browser suites — run `52526071492`: موفق؛ هر ۶ job موفق، شامل Firefox، WebKit، Public UI، Builder/editor، SEO و sitemap چندزبانه.
- MariaDB integration — run `52526071438`: موفق؛ MariaDB 10.11 و 11.4.

این تأیید فقط رفتار شمارش و اعلان همگام‌سازی و مجموعه آزمون‌های ثبت‌شده را پوشش می‌دهد؛ آزمون end-to-end با داده خصوصی نصب XAMPP و انتقال واقعی GitHub همچنان در فهرست کارهای باز باقی است.


## بازیابی آرشیو مرجوعی حذف‌شده از GitHub — ۱۴۰۵/۱۰/۰۸

- اصلاح کد: `786dffe4263f458fbd1374679b6361aa0ddded2a`
- آزمون رگرسیون: `72050738b8f9b059d2b8859aba7dc0484f62da68`
- retry اکنون فقط به وجود مسیر ثبت‌شده اعتماد نمی‌کند؛ فایل آرشیو را از GitHub می‌خواند، hash payload را با رکورد immutable مقایسه می‌کند و فایل مفقود/ناسازگار را بازسازی می‌کند.
- فایل دلیل مرجوعی نیز از نظر site، module، order، hash تحویل و reason با رکورد محلی تطبیق داده می‌شود؛ در صورت حذف یا ناسازگاری، دوباره منتشر می‌شود.
- آزمون lifecycle یک سناریوی failure-injection اضافه کرد: حذف هر دو فایل از مخزن پس از ثبت موفق، سپس اجرای retry و اثبات بازسازی همان دو مسیر بدون ساخت رکورد محلی دوم.
- PHP isolated tests — run `52527046708`: موفق؛ lifecycle integration با ۱۶۷ assertion، recovery integration با ۱۰۰ assertion و سایر آزمون‌های ایزوله موفق.
- PHP module checks — run `52527046564`: موفق.
- SEO editor checks — run `52527053613`: موفق.
- Windows tests — run `52527053623`: اجرای مجموعه تست ویندوز موفق؛ مرحله بارگذاری گزارش در حال خاتمه بود.
- Expanded UI/SEO — run `52527053539`: پنج job موفق، شامل WebKit، Public UI، Builder، sitemap چندزبانه و SEO؛ Firefox هنگام ثبت این گزارش هنوز در حال اجرا بود و نتیجه نهایی آن تأیید نشده است.

این مورد تا پایان Firefox و تکمیل نهایی runها پیگیری می‌شود؛ آزمون یکپارچهٔ کامل تابع بازسازی چندزبانه با MariaDB و transport واحد همچنان باز است.

## ترمیم آرشیو مرجوعی خراب‌شده و تأیید CI — ۱۴۰۵/۱۰/۰۸

- اصلاح آزمون: `16545a686d30ac7a48f209e567ff96eed7c4c5c4`
- در اجرای نخست، assertion جدید از فیلد عمومی `delivery_sha256` به‌جای hash ذخیره‌شده در index محلی یعنی `returned_delivery_sha256` استفاده می‌کرد؛ آزمون این خطای خودش را آشکار کرد. assertion به فیلد صحیح تغییر یافت.
- سناریوی جدید پس از حذف آرشیو و فایل دلیل، محتوای فایل آرشیو را با payload دست‌کاری‌شده و فایل دلیل را با order_id و reason متعلق به رکورد دیگری جایگزین می‌کند؛ retry باید هر دو را در همان مسیرهای immutable ترمیم کند.
- PHP syntax and tests — run `52527698174`: موفق؛ lint و آزمون‌های ایزوله موفق.
- PHP module checks — run `52527698307`: موفق.
- Windows tests — run `52527698232`: موفق.
- SEO editor checks — run `52527698168`: موفق.
- Expanded UI/SEO/browser suites — run `52527698181`: هر ۶ job موفق، شامل Firefox، WebKit، Public UI، Builder/editor، SEO و sitemap چندزبانه.
- این تغییر فقط تست lifecycle را تغییر داد؛ workflow اختصاصی MariaDB به‌علت فیلتر مسیرهای خود برای این commit اجرا نشد. آخرین آزمون MariaDB سبز ثبت‌شده مربوط به commit قبلی است و این گزارش ادعای اجرای مجدد آن را ندارد.
- آزمون یکپارچهٔ کامل تابع requeue با DB و transport واحد، شامل قطع بین انتشار حافظه و آرشیو مرجوعی، همچنان باز است.
