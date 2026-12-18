# مرحله ۲۰ — قرارداد API داده برای همگام‌سازی سایت

## محدوده این مرحله
این مرحله فقط قرارداد نسخه ۱ API را تعریف می‌کند. هیچ endpoint سمت سایت، جدول دیتابیس، کلید احراز هویت یا عملیات نوشتن در این مرحله ساخته یا فعال نمی‌شود. پیاده‌سازی احراز هویت در مرحله ۲۱ و outbox/inbox و idempotency در مرحله ۲۲ است.

## اصل طراحی
- آدرس پایه برای هر پروفایل به‌صورت پویا از origin همان سایت ساخته می‌شود: `https://{siteHost}/api/site-sync/v1`. هیچ دامنه یا مسیر سایت hard-code نیست.
- API فقط collectionهای منطقی و allowlist‌شده را منتشر می‌کند؛ نام جدول، نام ستون یا SQL خام بخشی از قرارداد نیست.
- هر رکورد شناسه پایدار و opaque، revision تحت مالکیت سرور، زمان UTC و payload محدود به schema همان collection دارد.
- شناسه رکورد نباید الزاماً عدد دیتابیس باشد؛ UUID، ULID یا رشته opaque مجاز است.
- سرور فقط فیلدهای قابل‌خواندن/نوشتن اعلام‌شده را می‌پذیرد. رمزها، session، token، فایل‌های محیطی، تنظیمات اتصال و داده‌های داخلی هرگز در payload مجاز نیستند.
- pagination فقط cursor-based و cursorها opaque هستند؛ offset و صفحه‌بندی مبتنی بر شماره صفحه برای snapshot همگام‌سازی مجاز نیست.
- preview کاملاً بدون نوشتن است. apply در قرارداد، یک batch اتمیک است؛ یا همه عملیات commit می‌شوند یا هیچ‌کدام.
- هر تغییر expectedRevision دارد: مقدار null فقط ایجاد رکورد جدید را مجاز می‌کند؛ مقدار غیر null شرط تطبیق revision پیش از update/delete است.
- delete در مدل داده به شکل state=deleted و tombstone تعریف شده؛ پاک‌سازی فیزیکی رکورد در جریان sync ممنوع است. جزئیات retention و conflict در مرحله ۲۴ تعیین می‌شود.
- نام collection و schema از capability endpoint دریافت می‌شوند؛ کلاینت نباید نام جدول یا مدل دیتابیس را حدس بزند.

## Endpointهای نسخه ۱
| Method | Path | کارکرد |
|---|---|---|
| GET | `/capabilities` | نسخه API، شناسه سرور، قابلیت‌ها و سقف‌های اجرایی |
| GET | `/collections` | فهرست collectionهای مجاز و schema و فیلدهای قابل‌خواندن و نوشتن |
| GET | `/collections/{collection}/records` | خواندن snapshot صفحه‌بندی‌شده با cursor پایدار |
| POST | `/changes/preview` | اعتبارسنجی batch بدون تغییر داده |
| POST | `/changes/apply` | ثبت اتمیک batch؛ اجرای آن تا مراحل بعدی غیرفعال می‌ماند |

مشخصات کامل request/response و schemaها در `contracts/site-sync-v1.openapi.json` است.

## قواعد داده و اندازه
- سقف اولیه قرارداد: ۲۰۰ رکورد در هر صفحه، ۱۰۰ operation در هر batch، حداکثر ۱ MiB برای payload هر رکورد و ۵ MiB برای هر درخواست. سرور می‌تواند limit پایین‌تری اعلام کند؛ کلاینت هرگز از سقف سخت قرارداد عبور نمی‌کند.
- زمان‌ها RFC 3339/ISO 8601 با UTC هستند.
- revision و cursor رشته opaque هستند؛ مقایسه یا تولید آن‌ها در کلاینت ممنوع است.
- schema هر collection باید `additionalProperties: false` داشته باشد و فیلدهای writable را صریحاً محدود کند.
- پاسخ خطا از قالب Problem Details با code ثابت، requestId و retryable پیروی می‌کند؛ جزئیات SQL، مسیر فایل، stack trace و اطلاعات محرمانه افشا نمی‌شوند.
- در پاسخ 429 باید Retry-After ارسال شود. خطای 409 برای revision conflict یا استفاده مجدد از idempotency key با payload متفاوت است.
- HTTPS با اعتبارسنجی کامل گواهی اجباری است؛ credential در URL یا query string ممنوع است و redirect به origin دیگر پذیرفته نمی‌شود.
- BearerAuth در OpenAPI به‌عنوان جایگاه قرارداد ثبت شده؛ چرخه عمر و صدور/ابطال کلید در مرحله ۲۱ طراحی می‌شود. کلید واقعی در این commit وجود ندارد.
- Idempotency-Key در قرارداد apply الزامی است؛ ذخیره پایدار inbox/outbox و رفتار replay در مرحله ۲۲ پیاده‌سازی می‌شود.
- Preview تضمین قفل یا رزرو داده نیست؛ apply باید همه preconditionها را مجدداً در تراکنش بررسی کند.

## نگاشت داده
- قرارداد با collectionهای منطقی مستقل از ساختار فیزیکی MySQL/MariaDB کار می‌کند.
- هر سایت مسئول mapping بین collection و جدول/سرویس داخلی خود است.
- فقط collectionهای مشخص‌شده توسط مدیر/پیاده‌سازی سایت فعال می‌شوند؛ دسترسی پیش‌فرض deny است.
- هر collection باید tenant/user scope داشته باشد و سرور شناسه کاربر/سایت را از هویت احراز‌شده استخراج کند، نه از فیلد ارسالی کلاینت.
- برای جلوگیری از نشت اطلاعات، فیلدهای هر collection در دو فهرست readableFields و writableFields جداگانه تعریف می‌شوند.
- قرارداد به مدل داده فعلی یک سایت یا نام جدول خاص وابسته نیست و می‌تواند در سایت‌های PHP/MySQL دیگر نیز پیاده‌سازی شود.

## وضعیت پیاده‌سازی و تست
- این سند و OpenAPI، مشخصات طراحی هستند؛ API server و انتقال دیتابیس هنوز اجرا نمی‌شوند.
- تست‌های Node.js ساختار OpenAPI، endpointهای اصلی، سقف‌ها، revision و idempotency header را بررسی می‌کنند.
- مرحله بعد: ۲۱ — احراز هویت API و مدیریت کلیدهای سایت.
- تست endpoint واقعی، دیتابیس، TLS و permission در سایت staging بعد از پیاده‌سازی سمت سایت انجام خواهد شد.

## فایل‌ها
- `contracts/site-sync-v1.openapi.json`
- `test/data-api-contract.test.js`
- `docs/STAGE-20-API-CONTRACT.md`
