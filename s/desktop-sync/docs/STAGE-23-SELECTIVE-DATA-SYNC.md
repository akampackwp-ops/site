# مرحله ۲۳ — همگام‌سازی انتخابی داده‌ها و رکوردهای محتوایی

## هدف
این مرحله discovery و انتخاب collectionهای داده را برای هر سایت فعال می‌کند و امکان دریافت صفحه‌های خواندنی به Inbox امن را می‌دهد. داده‌ها فقط preview می‌شوند؛ هیچ جدول محلی یا دیتابیس سایت تغییر نمی‌کند.

## API client
- ماژول `src/site-api-client.js` فقط GET دارد و endpointهای زیر را مصرف می‌کند:
  - `GET /api/site-sync/v1/capabilities`
  - `GET /api/site-sync/v1/collections`
  - `GET /api/site-sync/v1/collections/{collection}/records`
- base URL از URL عمومی پروفایل استخراج می‌شود؛ فقط HTTPS origin مجاز است و path/query/fragment/userinfo در URL ورودی رد می‌شود.
- مسیر API ثابت و بدون نام دامنه hard-code شده است.
- کلید API از مخزن safeStorage فقط در Main خوانده می‌شود و فقط در header `Authorization: Bearer` ارسال می‌شود.
- redirect با `redirect: manual` رد می‌شود؛ پاسخ origin دیگر پذیرفته نمی‌شود.
- timeout پیش‌فرض ۱۵ ثانیه و سقف پاسخ ۵ MiB است.
- فقط `application/json` پذیرفته می‌شود؛ JSON خراب، version غیر ۱.۰، ساختار نامعتبر و پاسخ بیش از حد رد می‌شوند.
- خطاها sanitized هستند و body خطای سرور یا token را به history/Renderer منتقل نمی‌کنند.

## انتخاب collection
- discovery فقط وقتی feature خواندن در capabilities فعال باشد ادامه پیدا می‌کند.
- فهرست collectionها از سرور دریافت می‌شود؛ نام‌ها، فیلدهای readable/writable، جهت sync و محدودیت‌ها اعتبارسنجی می‌شوند.
- فقط collectionهای `pull-only` و `bidirectional` قابل انتخاب‌اند؛ `push-only` غیرفعال است.
- هر انتخاب مجدداً در برابر allowlist تازه سرور اعتبارسنجی می‌شود.
- انتخاب‌ها به تفکیک پروفایل در `userData/site-sync-data/data-sync-settings/` ذخیره می‌شوند و شامل secret نیستند.

## دریافت و preview
- صفحه با cursor و snapshot opaque سرور درخواست می‌شود؛ cursor ساخته یا دستکاری نمی‌شود.
- هر رکورد باید id/revision/update time/state/data معتبر داشته باشد.
- فیلدهای data باید عضو readableFields همان collection باشند؛ فیلد خارج از allowlist باعث توقف می‌شود.
- صفحه ابتدا با safeStorage در Inbox مرحله ۲۲ رمزگذاری و atomic ذخیره می‌شود.
- پس از ذخیره موفق، فقط metadata و حداکثر ۲۰ رکورد برای preview به Renderer بازگردانده می‌شود؛ هر preview متن ساده است و به‌عنوان HTML اجرا نمی‌شود.
- صفحه pending پس از restart قابل بازیابی است.
- تا اعمال موفق صفحه در دیتابیس مقصد محلی و acknowledge صریح، صفحه بعدی دریافت نمی‌شود و cursor جلو نمی‌رود.
- صفحه آخر snapshot با nextCursor=null به‌عنوان تکمیل‌شده تشخیص داده می‌شود.

## مواردی که عمداً فعال نیستند
- هیچ POST/PUT/PATCH/DELETE به API اجرا نمی‌شود.
- outbox ارسال نمی‌شود و داده محلی به سرور Push نمی‌شود.
- هیچ SQL یا local database write اجرا نمی‌شود.
- acknowledge صفحه و cursor advance به مرحله ۲۶/۲۷ موکول است.
- حذف فیزیکی رکوردها یا tombstone processing به مرحله ۲۴ موکول است.
- endpointهای واقعی API سمت سایت هنوز نصب نشده‌اند؛ در پاسخ 404، UI پیام عدم پیاده‌سازی endpoint را نشان می‌دهد و موفقیت ساختگی اعلام نمی‌کند.

## تست و محدودیت
- تست‌ها HTTPS-only URL، عدم افشای token در URL، Bearer header، redirect، unauthorized/forbidden، content type، JSON، سقف پاسخ، version، collection allowlist و field allowlist را پوشش می‌دهند.
- تست‌های واحد در GitHub Actions اجرا می‌شوند.
- تست GUI ویندوز، API واقعی staging، گواهی TLS روی هاست‌های واقعی و تست صفحات حجیم باقی است.
