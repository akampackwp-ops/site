# مرحله ۱۵ — اجرای Push کنترل‌شده

## دامنه
این مرحله اجرای انتقال از پوشه محلی به مقصد ریموت (Push) را اضافه می‌کند. Pull در مرحله ۱۶ ساخته می‌شود. هیچ conflict، protected یا uncomparable به‌صورت خودکار اعمال نمی‌شود.

## پیش‌شرط‌ها
- اسکن موفق هر دو سمت، baseline معتبر و compare بدون تغییر scope.
- Transfer Plan تازه و fingerprint منطبق با درخواست.
- تأیید جداگانه عملیات مخرب و تأیید native نهایی اجرای Push.
- برای هر عملیات مخرب، Backup کامل همان عملیات و نشست Backup با وضعیت complete.
- بررسی مجدد SHA-256 فایل‌های Backup درست پیش از اجرا.

## انواع عملیات
- upload برای فایل جدید و overwrite فایل موجود.
- delete-remote برای حذف فایل مقصد پس از Backup و تأیید.
- rename-remote برای انتقال نام فایل در مقصد، با بررسی hash فایل مبدأ و نبودن مقصد جدید.

## موتور اجرا
- ماژول src/push-executor.js فقط عملیات Push را می‌پذیرد.
- هر بسته حداکثر ۲۵ عملیات دارد؛ Main طرح بزرگ‌تر را به بسته‌های متوالی تقسیم می‌کند.
- با شکست یک عملیات، همان بسته و بسته‌های بعدی متوقف می‌شوند؛ نتیجه partial شامل عملیات موفق قبلی و مورد ناموفق است.
- حداکثر یک retry فقط برای خطاهای transient شبکه (مانند ECONNRESET و ETIMEDOUT) انجام می‌شود.
- اجرای مجدد overwrite اگر مقصد از قبل دقیقاً برابر منبع باشد به‌عنوان already-applied شناخته می‌شود؛ delete و rename نیز حالت‌های idempotent محدود دارند.

## اتصال و انتقال
- SFTP با host-key pinning و FTPS با TLS معتبر (حداقل TLS 1.2 و rejectUnauthorized) اجرا می‌شوند.
- FTP ساده پشتیبانی نمی‌شود.
- منبع محلی برای upload و rename درست پیش از اجرا با SHA-256، اندازه، mtime و inode بررسی می‌شود؛ symlink و مسیر خارج از ریشه رد می‌شوند.
- مقصد ریموت درست پیش از overwrite/delete/rename دوباره hash می‌شود؛ تغییر مقصد پس از Backup موجب توقف عملیات است.
- upload ابتدا به فایل موقت ریموت می‌رود؛ پس از بررسی precondition مقصد، فایل موقت جایگزین می‌شود و hash و اندازه نسخه نهایی دوباره کنترل می‌شود.
- delete پس از بررسی مجدد hash اجرا و سپس نبودن فایل تأیید می‌شود.
- rename پس از بررسی hash مسیر قدیمی و نبودن مقصد جدید انجام می‌شود؛ hash مقصد نهایی دوباره بررسی می‌شود.

## تأیید و Backup
- Renderer فقط profileId و fingerprint طرح را ارسال می‌کند؛ عملیات و مسیرها در Main از manifestهای ذخیره‌شده بازسازی می‌شوند.
- عملیات مخرب Push باید در رسید تأیید همان fingerprint باشند و در manifest کامل Backup همان نشست حضور داشته باشند.
- پیش از شروع و پس از تأیید نهایی native، fingerprint طرح و رسید بررسی می‌شوند.
- نشست Backup باید با fingerprint و فهرست شناسه عملیات رسید تطبیق داشته باشد؛ تمام فایل‌های ذخیره‌شده دوباره hash و size می‌شوند.
- تأیید اجرای Push در پنجره native با گزینه پیش‌فرض انصراف انجام می‌شود.
- پس از موفقیت یا توقف ناقص، رسیدها در حافظه باطل می‌شوند. baseline خودکار تغییر نمی‌کند.

## رابط کاربری
- دکمه اجرای Push فقط وقتی عملیات Push وجود دارد نمایش داده می‌شود.
- اگر Push شامل عملیات مخرب باشد، دکمه تا تأیید همه عملیات مخرب Push و تکمیل Backup غیرفعال است.
- اجرای Push از پنجره native تأیید نهایی می‌گیرد.
- نتیجه کامل و partial جداگانه نمایش داده می‌شود؛ پس از هر دو حالت، اسکن مجدد دو سمت لازم است.

## فایل‌ها
- src/push-executor.js: اجرای دسته‌ای، کنترل precondition، retry محدود و hash verification.
- src/sftp-connection.js: adapter نوشتن SFTP با host-key pinning.
- src/ftps-connection.js: adapter نوشتن FTPS با TLS سخت‌گیرانه.
- src/main.js: کنترل fingerprint/approval/backup و تأیید native.
- src/preload.js: API محدود executePush.
- src/renderer/app.js: دکمه Push و گزارش کامل/ناقص.
- test/push-executor.test.js: تست‌های adapter حافظه‌ای برای upload/overwrite/delete/rename/retry/partial/symlink.
- test/sftp-connection.test.js و test/ftps-connection.test.js: تست adapterهای امن.

## وضعیت آزمون و محدودیت
- مجموعه آزمون Node.js در GitHub Actions روی Node.js 22 اجرا شد: **۹۸ موفق، صفر ناموفق**.
- تست Electron/GUI ویندوز و آزمایش واقعی SFTP/FTPS روی هاست staging باقی است.
- تا پیش از این آزمون‌ها، روی سایت اصلی Push اجرا نکن.
- انتقال دسته‌ای حداکثر ۲۵ عملیات دارد؛ Push و Pull هم‌زمان برای یک پروفایل با قفل مشترک مسدود می‌شوند و اسکن/ویرایش همان پروفایل تا پایان انتقال متوقف است.
- عملیات در حال اجرا با بستن اجباری برنامه ممکن است نیمه‌تمام بماند؛ Backup معتبر و اسکن مجدد برای تعیین وضعیت لازم است.

## مرحله بعد
مرحله ۱۷: بررسی صحت انتقال با hash و ثبت baseline مشترک پس از تأیید وضعیت نهایی دو سمت.
