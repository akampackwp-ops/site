# مرحله ۲۵ — migration نسخه‌بندی‌شده دیتابیس

## محدوده و مرزبندی
این مرحله یک SQLite محلی برای وضعیت همگام‌سازی برنامه Electron ایجاد می‌کند. این دیتابیس دیتابیس سایت یا WordPress نیست؛ هیچ اتصال MySQL، SQL خام، schema migration روی هاست یا API write در این مرحله وجود ندارد.

## محل ذخیره
- فایل: userData/site-sync-data/data-state.sqlite
- Backup ارتقا: userData/site-sync-data/database-backups/
- مسیرها فقط در Main و از app.getPath('userData') ساخته می‌شوند.
- کلید پروفایل در جداول به شکل SHA-256 ذخیره می‌شود؛ شناسه خام پروفایل در این SQLite ثبت نمی‌شود.

## migrationها
ماژول src/data-database.js از node:sqlite داخلی Node/Electron استفاده می‌کند و وابستگی native جداگانه اضافه نمی‌کند.

| نسخه | نام | ساختار |
|---|---|---|
| 1 | record-baselines-and-cursors | schema_migrations, record_baselines, data_cursors, data_conflicts |
| 2 | explicit-tombstones-and-query-indexes | record_tombstones و indexهای لازم |

- schema_migrations شامل version، name، checksum کد migration و applied_at است.
- migrationها بر اساس version مرتب و فقط به‌صورت پیوسته اجرا می‌شوند.
- checksum یا name تغییرکرده، نسخه ناشناخته، نسخه گسسته، دیتابیس با schema ناشناخته یا نسخه جدیدتر از برنامه رد می‌شود.
- هر migration در BEGIN IMMEDIATE اجرا و تنها پس از ثبت migration row با COMMIT تثبیت می‌شود.
- خطا باعث ROLLBACK و توقف startup می‌شود؛ خطای migration به‌صورت موفقیت پنهان نمی‌شود.

## Backup و بازیابی
- پیش از هر ارتقا روی دیتابیس موجود، اتصال SQLite بسته می‌شود و فایل فعلی با نام یکتا در database-backups کپی می‌شود.
- Backup با COPYFILE_EXCL ساخته و permission آن 0600 می‌شود؛ overwrite یا pruning خودکار نداریم.
- در شکست migration، تراکنش rollback و Backup حفظ می‌شود؛ دیتابیس قبلی در نسخه قبلی باقی می‌ماند.
- ساخت دیتابیس تازه Backup اولیه غیرضروری ایجاد نمی‌کند.
- SQLite با journal_mode=DELETE, synchronous=FULL, foreign_keys=ON و busy_timeout تنظیم می‌شود؛ quick_check پیش از migration اجرا می‌شود.
- مسیر symlink یا فایل غیرعادی به‌عنوان دیتابیس پذیرفته نمی‌شود.

## حفاظت داده
- payload رکوردهای active در record_baselines.data_ciphertext با Electron safeStorage رمزگذاری می‌شود؛ plaintext fallback ممنوع است.
- fingerprint از JSON canonical و state ساخته می‌شود و هنگام خواندن پس از decrypt دوباره کنترل می‌شود.
- رکورد deleted فقط با data خالی، revision معتبر و deletedAt معتبر ذخیره می‌شود؛ metadata آن در record_tombstones مستقل قرار می‌گیرد.
- در نبود safeStorage، خطای decrypt یا mismatch fingerprint، عملیات fail closed است.
- profile_key در تمام جداول با SHA-256 شناسه سایت ساخته می‌شود.
- حذف پروفایل، رکوردهای baseline، cursor، conflict و tombstone همان profile_key را در یک transaction حذف می‌کند.

## API داخلی فعلی
- initialize() اجرای migrationها و برگرداندن schema version/counts.
- getStatus() فقط metadata تعداد رکوردها و نسخه schema را می‌دهد.
- storeBaselinePage(profileId, collection, snapshotRevision, records) صفحه baseline را در یک transaction ذخیره می‌کند؛ هر صفحه حداکثر ۲۰۰ رکورد و هر رکورد حداکثر ۱ MiB است.
- listBaselineRecords(profileId, collection) داده را با safeStorage باز می‌کند و fingerprint را دوباره بررسی می‌کند.
- removeProfile(profileId) فقط state همان پروفایل را پاک می‌کند.
- close() اتصال SQLite را می‌بندد.

این API هنوز از Inbox فراخوانی نمی‌شود؛ ذخیره baseline به معنای اعمال رکورد روی دیتابیس سایت نیست. صفحه Inbox همچنان pending می‌ماند و cursor جلو نمی‌رود تا مرحله ۲۶ جریان apply محلی/تأیید را طراحی کند.

## تست و محدودیت
۹ تست Node.js روی Node 22.16 اجرا شد و همگی موفق بودند:
- schema تازه و restart idempotent
- رمزگذاری baseline و tombstone
- رد tombstone نامعتبر و شناسه تکراری بدون write ناقص
- رد safeStorage غیرفعال
- تشخیص ciphertext/fingerprint خراب
- Backup و rollback migration شکست‌خورده
- رد checksum دستکاری‌شده
- جداسازی state پروفایل‌ها
- Backup دیتابیس v1 پیش از ارتقا به v2

node:sqlite در Node 22 experimental warning دارد. CI روی Node 22 اجرا می‌شود؛ تست Electron 35 روی Windows، GUI و staging واقعی هنوز انجام نشده است. در صورت ناسازگاری runtime ویندوز، migration نباید دور زده شود؛ باید driver سازگار در مرحله بسته‌بندی بررسی شود.
