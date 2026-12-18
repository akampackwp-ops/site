# مرحله ۲۶ — UI مدیریت دیتابیس و پیش‌نمایش تغییرات داده

## قابلیت‌های رابط
در تب هر سایت، بخش «مدیریت دیتابیس و پیش‌نمایش تغییرات» اضافه شده است:
- schema version دیتابیس SQLite محلی.
- تعداد baselineها، tombstoneها، conflictهای ثبت‌شده و cursorهای SQLite برای همان پروفایل.
- تعداد Inbox pending و Outbox queued.
- انتخاب collection از میان مجموعه‌های pull-enabled و انتخاب‌شده.
- ساخت پیش‌نمایش صفحه pending در برابر baseline ذخیره‌شده.
- نمایش وضعیت هر رکورد، علت طبقه‌بندی، revision سمت سرور، زمان tombstone و preview محتوای محدودشده.

## جریان پیش‌نمایش
1. کاربر collection را در فهرست مجاز API انتخاب می‌کند.
2. صفحه دریافت‌شده در Inbox رمزگذاری‌شده و pending باقی می‌ماند.
3. Main شناسه رکوردهای همان صفحه را استخراج می‌کند و فقط baseline همان شناسه‌ها را با query پارامتری می‌خواند.
4. src/data-preview.js مقایسه read-only را انجام می‌دهد:
   - remote-only-change: تغییر سمت سایت نسبت به baseline.
   - remote-only-create: رکورد جدید سمت سایت که baseline ندارد.
   - unchanged: محتوای سایت با baseline برابر است.
   - conflict: حالت‌هایی مانند tombstone بدون baseline معتبر یا تغییر متعارض.
5. نتیجه فقط در Renderer نمایش داده می‌شود و در دیتابیس ذخیره نمی‌شود.

## محافظت در برابر تشخیص حذف اشتباه
API صفحه‌بندی‌شده است؛ نبود رکورد در صفحه جاری به معنای حذف نیست. برای همین فقط شناسه‌هایی که واقعاً در صفحه جاری وجود دارند با baseline تطبیق داده می‌شوند. tombstone صریح با state=deleted و deletedAt معتبر، حذف منطقی محسوب می‌شود؛ هیچ حذف فیزیکی انجام نمی‌شود.

## محدودیت مهم
این مرحله هنوز دیتابیس واقعی محتوای محلی WordPress را ندارد و به آن وصل نمی‌شود. baseline به‌عنوان وضعیت قبلی و local side برابر baseline در موتور compare استفاده می‌شود تا فقط delta ریموت مشخص شود. بنابراین این preview، مقایسه واقعی سه‌طرفه local DB/server DB نیست و UI این موضوع را اعلام می‌کند.

## امنیت و عدم تغییر داده
- IPCها فقط profileId و collection را می‌پذیرند؛ مسیر فایل یا SQL از Renderer دریافت نمی‌شود.
- Main وجود پروفایل، انتخاب collection و pending Inbox را بررسی می‌کند.
- lookup baseline با پارامترهای SQLite و حداکثر ۲۰۰ شناسه انجام می‌شود.
- داده نمایشی با textContent نمایش داده می‌شود؛ HTML یا script اجرا نمی‌شود.
- حداکثر ۲۰۰ رکورد در هر صفحه و ۱۲۰۰ کاراکتر preview برای هر رکورد.
- هیچ Inbox acknowledgement، baseline write، API apply، physical delete یا cursor advance وجود ندارد.
- دکمه‌ای برای Apply در این مرحله ساخته نشده است.

## فایل‌ها
- src/data-database.js: فیلتر lookup baseline و آمار scoped به پروفایل.
- src/data-preview.js: منطق pure پیش‌نمایش.
- src/main.js: IPCهای data-db:overview و data-db:preview-page.
- src/preload.js: bridge محدود و typed به دو IPC.
- src/renderer/app.js و styles.css: UI وضعیت و preview.
- test/data-preview.test.js: تست منطق preview.
- test/data-database.test.js: تست جداسازی پروفایل و فیلتر ID.

## تست و محدودیت
- تست‌های واحد data-preview: ۵ مورد.
- تست‌های data-database: ۱۱ مورد.
- نتیجه نهایی تست‌های repository باید از GitHub Actions تأیید شود.
- GUI Electron روی Windows و staging واقعی API هنوز تست نشده‌اند.
- مرحله بعد تست یکپارچه و failure injection است؛ تا آن زمان Apply واقعی داده فعال نمی‌شود.
