# مرحله ۲۲ — Outbox/Inbox پایدار و Idempotency رکوردها

## هدف و محدوده
این مرحله لایه ذخیره‌سازی محلی قابل بازیابی برای همگام‌سازی داده را ایجاد می‌کند. هیچ درخواست شبکه‌ای برای apply یا دریافت رکورد اجرا نمی‌شود و هیچ جدول دیتابیس سایت تغییر نمی‌کند. مرحله ۲۳ از این صف‌ها برای همگام‌سازی انتخابی استفاده خواهد کرد.

## ذخیره‌سازی امن
- برای هر پروفایل سایت یک فایل مستقل در `userData/site-sync-data/data-queues/` ساخته می‌شود؛ نام فایل SHA-256 شناسه پروفایل است.
- payload کامل batchهای outbox و pageهای inbox با Electron safeStorage رمزگذاری می‌شود؛ JSON روی دیسک فقط metadata، وضعیت، hash و ciphertext دارد.
- اگر safeStorage در دسترس نباشد، enqueue/receive متوقف می‌شود؛ هیچ fallback plaintext وجود ندارد.
- نوشتن با فایل موقت یکتا، مجوز محدود و rename اتمیک انجام می‌شود.
- JSON خراب، schema ناشناخته یا hash نامنطبق هرگز خودکار بازنویسی نمی‌شود.
- قفل سریالی درون‌پردازه‌ای برای جلوگیری از lost update هم‌زمان در هر پروفایل اعمال شده است.

## Outbox
- هر batch شامل UUID پایدار، clientId، ۱ تا ۱۰۰ operation و payload مطابق قرارداد OpenAPI است.
- اندازه کل batch حداکثر ۵ MiB و اندازه data هر رکورد حداکثر ۱ MiB است.
- هنگام enqueue یک Idempotency-Key تصادفی ۲۵۶ بیتی ساخته و همراه batch ذخیره می‌شود.
- ثبت دوباره همان batchId با payload یکسان idempotent است؛ batchId یکسان با payload متفاوت با خطای idempotency conflict رد می‌شود.
- پیش از هر ارسال آینده، claim وضعیت را به sending تغییر می‌دهد و attempt را پایدار می‌کند.
- وضعیت sending دارای lease است؛ در restart یا انقضای lease، batch به queued برمی‌گردد و همان idempotency key حفظ می‌شود.
- نتیجه applied فقط وقتی پذیرفته می‌شود که پاسخ سرور atomic=true و batchId منطبق داشته باشد.
- conflict وضعیت terminal است و خودکار retry نمی‌شود. خطای transient به queued با backoff محدود برمی‌گردد و کلید ثابت می‌ماند؛ خطای دائمی failed می‌شود.
- payload پس از نتیجه applied پاک می‌شود. برای conflict و failure، payload همچنان رمزگذاری‌شده باقی می‌ماند تا مراحل بعد امکان بررسی/حل تعارض یا retry کنترل‌شده داشته باشند.
- هنگام فشرده‌سازی صف، metadata فشرده idempotency برای batchهای terminal در ledger باقی می‌ماند؛ کلید و hash حتی پس از حذف payload حفظ می‌شوند تا enqueue مجدد batch قدیمی کلید تازه نسازد.
- هیچ عملیات شبکه‌ای در این مرحله اجرا نمی‌شود.

## Inbox
- هر صفحه API با apiVersion، collection، snapshotRevision، records و nextCursor اعتبارسنجی می‌شود.
- سقف هر صفحه ۲۰۰ رکورد و سقف هر رکورد ۱ MiB است؛ سقف کل payload صفحه ۵ MiB.
- هر صفحه با شناسه پایدار مشتق‌شده از collection، snapshot و request cursor deduplicate می‌شود.
- payload صفحه قبل از آنکه cursor جلو برود با safeStorage رمزگذاری و اتمیک ذخیره می‌شود.
- هر collection در هر لحظه حداکثر یک صفحه pending دارد؛ صفحه بعدی تا اعمال و acknowledge صفحه جاری پذیرفته نمی‌شود.
- cursor فقط پس از acknowledge صریح صفحه‌ای که در مقصد محلی اعمال شده جلو می‌رود؛ restart باعث از دست رفتن صفحه pending نمی‌شود.
- reset صریح یک collection فقط وقتی صفحه pending ندارد مجاز است و cursor و ledger صفحه‌های همان collection را پاک می‌کند تا full rescan کنترل‌شده ممکن باشد.
- snapshotRevision در تمام صفحات یک snapshot باید ثابت بماند؛ تغییر ناگهانی snapshot باعث توقف زنجیره می‌شود.
- tombstone با state=deleted و data خالی ذخیره می‌شود؛ حذف فیزیکی در این مرحله انجام نمی‌شود.

## ظرفیت و نگهداری
- حداکثر ۵۰۰ batch در outbox و ۲۰۰۰ صفحه در inbox.
- در ظرفیت کامل، payload/metadata کامل ورودی terminal یا صفحه acknowledged قدیمی از صف اصلی به ledger فشرده منتقل می‌شود؛ کلیدهای idempotency و شناسه/hash صفحه برای deduplication حفظ می‌شوند. هیچ batch pending یا صفحه inbox تأییدنشده حذف نمی‌شود.
- وضعیت summary فقط تعدادها و cursorهای غیرمحرمانه را به Renderer می‌دهد؛ payload رمزگشایی‌شده از IPC بیرون نمی‌رود.
- ledgerهای فشرده برای جلوگیری از تکرار batch/page پس از pruning حفظ می‌شوند؛ فقط metadata کم‌حجم در آن‌ها می‌ماند.
- حذف پروفایل، فایل صف همان پروفایل را حذف می‌کند.

## قرارداد سمت سرور
- Idempotency-Key برای یک batch منطقی باید در همه retryها ثابت بماند.
- سرور باید hash درخواست، نتیجه نهایی و عملیات دیتابیس را در یک transaction اتمیک ثبت کند.
- همان key با همان body باید پاسخ قبلی را replay کند؛ همان key با body متفاوت باید 409 بدهد.
- خواندن صفحه‌ای باید snapshotRevision و cursor پایدار داشته باشد. کلاینت تا اعمال durable صفحه فعلی نباید cursor بعدی را درخواست کند.
- اجرای server-side inbox/outbox، transaction و deduplication در endpointهای سایت هنوز پیاده‌سازی نشده است.

## تست و محدودیت
- تست‌ها شامل encryption-at-rest، stable idempotency، payload mismatch، claim/lease، restart recovery، retry، conflict، atomic apply result، inbox deduplication، cursor order، snapshot consistency، tombstone، safeStorage unavailable، corruption، profile isolation و concurrent writes هستند.
- GitHub Actions باید مجموعه کامل Node.js را اجرا کند.
- تست GUI ویندوز، safeStorage واقعی روی ویندوز و تست API روی staging باقی است.
