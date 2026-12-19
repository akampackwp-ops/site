# Desktop Site Sync

نرم‌افزار دسکتاپ ویندوز برای مدیریت چند سایت در یک پنجره و با تب‌های مستقل؛ با تجربه‌ای نزدیک به GitHub Desktop.

## وضعیت فعلی
- مرحله ۰: اسکلت Electron، پنجره امن و رابط اولیه.
- مرحله ۱: مدیریت پروفایل سایت، تب‌های پویا و ذخیره تنظیمات خارج از Repository.
- مرحله ۲: اعتبارسنجی ورودی‌ها، canonical کردن مسیر لوکال، جلوگیری از پروفایل‌های تکراری و schema version 2.
- مرحله ۳: مدیریت چرخه عمر رمزها با safeStorage و بازرمزگذاری کنترل‌شده.
- مرحله ۴: قواعد exclude و protected برای هر پروفایل، همراه مهاجرت schema version 3 و UI تنظیمات.
- مرحله ۵: اسکن محلی، manifest نسبی و SHA-256 جریانی؛ protected بدون hash و symlink بدون دنبال‌کردن.
- مرحله ۶: بررسی اتصال SFTP با pin کردن SHA-256 اثر انگشت کلید میزبان و تأیید مستقل کاربر.
- مرحله ۷: اتصال آزمایشی FTPS صریح با اعتبارسنجی سخت‌گیرانه TLS؛ FTP ساده مسدود است.
- مرحله ۸: اسکن ریموت SFTP/FTPS و ذخیره manifest مقصد با SHA-256 جریانی و اعمال قواعد exclude/protected.
- مرحله ۹: baseline مشترک صریح و موتور مقایسه سه‌طرفه.
- مرحله ۱۰: طبقه‌بندی دقیق افزودن/ویرایش/حذف، تشخیص rename یکتا، تعارض حذف-ویرایش و وضعیت uncomparable.
- مرحله ۱۱: مرور تغییرات با فیلتر، جست‌وجو و جزئیات سه‌ستونه baseline/لوکال/هاست؛ نمایش محدود به ۵۰۰ ردیف در هر نتیجه.
- مرحله ۱۲: ساخت Transfer Plan از compare تازه، نمایش dry-run عملیات Push/Pull، hashهای مورد انتظار و مشخص‌کردن عملیات مخرب؛ مقصد بدون hash معتبر رد می‌شود و preview پس از اسکن/compare مجدد باطل می‌شود؛ اجرای واقعی غیرفعال است.
- مرحله ۱۳: نمایش جزئیات کامل هر عملیات، انتخاب جداگانه عملیات مخرب و تأیید native در Main؛ رسید حافظه‌ای ۱۰ دقیقه‌ای و محدود به fingerprint/شناسه عملیات است؛ اجرای واقعی همچنان غیرفعال است.
- مرحله ۱۴: تهیه Backup محلی/ریموت از مقصد عملیات مخربِ تأییدشده در مخزن خصوصی userData؛ دریافت stream با SFTP pin شده یا FTPS/TLS، بررسی SHA-256 و اندازه از روی فایل ذخیره‌شده، manifest اتمیک و ثبت نشست failed در صورت خطا.
- مرحله ۱۵: اجرای Push در بسته‌های حداکثر ۲۵تایی با تأیید native؛ عملیات مخرب فقط با تأیید مستقل و Backup کامل، بررسی مجدد hash مقصد، انتقال موقت و hash verification نهایی اجرا می‌شوند. حداکثر یک retry برای خطای transient؛ در شکست، ادامه متوقف و وضعیت partial گزارش می‌شود. Push/Pull هم‌زمان برای هر پروفایل قفل است و baseline خودکار تغییر نمی‌کند.
- مرحله ۱۶: اجرای Pull با adapter خواندنی SFTP/FTPS؛ دانلود stream به file handle موقت با ایجاد انحصاری، بررسی hash/size، بررسی مجدد مقصد محلی و جایگزینی کنترل‌شده. حذف و rename محلی فقط با تأیید و Backup محلی اجرا می‌شوند؛ مسیرهای symlink/traversal رد و فایل‌های موقت از اسکن خارج می‌شوند.
- مرحله ۱۷: راستی‌آزمایی پس از انتقال با اسکن تازه لوکال و ریموت؛ baseline جدید فقط در صورت برابری کامل SHA-256 فایل‌های managed ثبت می‌شود و baseline قبلی در فایل جداگانه حفظ می‌شود.
- مرحله ۱۸: تاریخچه محلی عملیات برای هر سایت، گزارش موفق/ناموفق، مدت اجرا و خلاصه محدود نتیجه؛ حداکثر ۵۰۰ رکورد نگهداری و ۱۰۰ مورد آخر نمایش داده می‌شود.
- مرحله ۱۹: فهرست نشست‌های Backup و بازیابی کنترل‌شده فایل‌های overwrite/delete با بررسی post-state و SHA-256؛ rename و Backupهای قدیمی فاقد متادیتا پشتیبانی نمی‌شوند.
- مرحله ۲۰: قرارداد API نسخه ۱ با OpenAPI 3.1؛ discovery، collectionهای allowlist، خواندن cursor-based، preview بدون نوشتن و apply اتمیک تعریف شده‌اند. API سمت سایت هنوز پیاده‌سازی نشده است.
- مرحله ۲۱: نگهداری کلید API مستقل هر سایت با safeStorage، ورودی امن در UI، تأیید native برای تعویض/حذف و قرارداد صدور/rotation/revoke؛ endpoint واقعی سمت سایت هنوز پیاده‌سازی نشده است.
- مرحله ۲۲: outbox/inbox رمزگذاری‌شده و پایدار برای batchهای داده، Idempotency-Key ثابت در retry، recovery پس از restart و cursor صفحه‌ای که فقط پس از acknowledge جلو می‌رود؛ شبکه و apply واقعی هنوز متصل نیستند.
- مرحله ۲۳: API client فقط‌خواندنی، discovery و انتخاب collectionهای مجاز، دریافت صفحه داده به Inbox رمزگذاری‌شده و پیش‌نمایش؛ هنوز هیچ دیتابیس محلی/سایتی تغییر نمی‌کند.
- مرحله ۲۴: موتور مقایسه سه‌طرفه رکوردها، conflict و delete-vs-modify؛ tombstoneهای معتبر نگهداری می‌شوند و حذف فیزیکی فعال نیست.
- مرحله ۲۵: SQLite محلی نسخه‌دار برای baseline، revision، cursor، conflict و tombstone؛ migration checksumدار، تراکنش اتمیک، Backup پیش از ارتقا و payload رمزگذاری‌شده با safeStorage. این دیتابیس metadata برنامه است، نه دیتابیس سایت؛ هیچ apply یا SQL روی سایت اجرا نمی‌شود.
- مرحله ۲۶: UI وضعیت دیتابیس و صف‌ها، پیش‌نمایش فقط‌خواندنی صفحه Inbox نسبت به baseline رمزگذاری‌شده، طبقه‌بندی تغییرات و tombstone؛ بدون apply، حذف یا جلو بردن cursor.
- آزمون‌های path-policy، Scanner و mockهای اتصال SFTP/FTPS در CI اجرا می‌شوند؛ مجموعه آزمون‌های Node.js در CI موفق است. اتصال واقعی هاست و GUI ویندوز باقی است.
- مجموعه آزمون Node.js در GitHub Actions پس از مرحله ۱۹ موفق است؛ مرحله ۲۰ تست‌های ساختاری قرارداد API را اضافه می‌کند؛ اجرای Electron/GUI و safeStorage واقعی روی ویندوز هنوز تأیید نشده است.
- اتصال SFTP/FTPS و اسکن ریموت، Backup و اجرای کنترل‌شده Push/Pull ساخته شده‌اند؛ همگام‌سازی دیتابیس هنوز ساخته نشده است.
- آزمون‌های Node.js در CI موفق‌اند؛ تا تست روی هاست staging و GUI ویندوز، Push/Pull روی سایت اصلی استفاده نشود.

## اجرا
Node.js LTS نصب باشد؛ سپس در این پوشه:
- `npm install`
- `npm start`
- `npm test` (شامل تست‌های واحد و یکپارچه محلی)

## اصول محصول
- هیچ نام سایت، پوشه، دامنه یا مسیر در کد ثابت نیست.
- Compare و Preview پیش از هر Push/Pull اجباری است.
- Transfer Plan مرحله ۱۲ صرفاً dry-run است؛ تأیید مرحله ۱۳ فقط رسید موقت ایجاد می‌کند. اجرای واقعی Push/Pull در مراحل ۱۵ و ۱۶، فقط پس از تأیید native و Backup معتبر عملیات مخرب فعال می‌شود.
- حذف و تغییر دیتابیس بدون تأیید صریح ممنوع است.
- عملیات مخرب فایل تا تهیه و راستی‌آزمایی Backup معتبر از مقصد قابل اجرا نیست؛ مرحله ۱۴ هنوز فقط Backup می‌سازد و انتقال واقعی غیرفعال است.
- رمزها و کلیدها نباید وارد Git شوند.
- همگام‌سازی دیتابیس از طریق API اختصاصی و عملیات idempotent انجام می‌شود، نه جایگزینی کورکورانه SQL.

## مستندات
- `docs/ARCHITECTURE.md`
- `docs/ROADMAP.md`
- `docs/SECURITY.md`
- `docs/STAGE-01-PROFILES.md`
- `docs/STAGE-02-VALIDATION.md`
- `docs/STAGE-03-CREDENTIALS.md`
- `docs/STAGE-04-PATH-POLICY.md`
- `docs/STAGE-05-LOCAL-SCANNER.md`
- `docs/STAGE-06-SFTP-HOST-KEY.md`
- `docs/STAGE-07-FTPS-TLS.md`
- `docs/STAGE-08-REMOTE-SCANNER.md`
- `docs/STAGE-09-THREE-WAY-COMPARE.md`
- `docs/STAGE-10-CHANGE-CLASSIFICATION.md`
- `docs/STAGE-11-CHANGE-EXPLORER.md`
- `docs/STAGE-12-TRANSFER-PLAN.md`
- `docs/STAGE-13-DESTRUCTIVE-APPROVAL.md`
- `docs/STAGE-14-BACKUP.md`
- `docs/STAGE-15-PUSH-EXECUTION.md`
- `docs/STAGE-16-PULL-EXECUTION.md`
- `docs/STAGE-17-TRANSFER-VERIFICATION.md`
- `docs/STAGE-18-OPERATION-HISTORY.md`
- `docs/STAGE-19-ROLLBACK.md`
- `docs/STAGE-20-API-CONTRACT.md`
- `docs/STAGE-21-API-AUTH.md`
- `docs/STAGE-22-DATA-QUEUE.md`
- `docs/STAGE-23-SELECTIVE-DATA-SYNC.md`
- `docs/STAGE-24-DATA-CONFLICTS.md`
- `docs/STAGE-25-DATABASE-MIGRATIONS.md`
- `docs/STAGE-26-DATA-DATABASE-UI.md`
- `docs/STAGE-27-INTEGRATION-RECOVERY-TESTS.md`
- `contracts/site-sync-v1.openapi.json`
- `src/api-key-manager.js` و `test/api-key-manager.test.js`
- `src/data-sync-store.js` و `test/data-sync-store.test.js`
- `src/site-api-client.js` و `test/site-api-client.test.js`
- `src/data-sync-selection.js` و `test/data-sync-selection.test.js`
- `src/data-conflict.js` و `test/data-conflict.test.js`
- `src/data-database.js` و `test/data-database.test.js`
- `src/data-preview.js` و `test/data-preview.test.js`
- `test/integration-recovery.test.js`
- سند تحویل: `../documents/29-DESKTOP-SITE-SYNC-TOOL.md`


## امنیت و لاگ
مرحله ۲۸ ماژول پاک‌سازی لاگ و خطا (`src/security-utils.js`) و تست‌های جلوگیری از ذخیره secret در تاریخچه را اضافه کرده است. تست واقعی Electron/Windows و بازبینی نفوذ دستی هنوز لازم است.

## بسته‌بندی ویندوز — مرحله ۲۹
- `npm run pack:win`: بسته‌بندی unpacked برای بررسی.
- `npm run dist:win`: ساخت NSIS installer و portable x64 در `release/`.
- Workflow دستی: خروجی unsigned را به‌صورت artifact می‌سازد؛ tag با قالب `desktop-sync-v*` یک Draft Release ایجاد می‌کند.
- نصب‌کننده per-user است و داده‌های AppData را هنگام uninstall پاک نمی‌کند.
- امضای کد و auto-update خودکار هنوز فعال نیستند؛ قبل از انتشار عمومی باید روی Windows واقعی بررسی شوند.


## پذیرش نهایی — مرحله ۳۰
توسعه برنامه‌ریزی‌شده تکمیل شده است. پیش از استفاده عملی/انتشار عمومی، چک‌لیست `docs/STAGE-30-FINAL-ACCEPTANCE.md` باید روی Windows واقعی و سایت staging اجرا و نتیجه ثبت شود. CI Node.js به‌تنهایی نصب ویندوز، safeStorage و رفتار واقعی هاست را تأیید نمی‌کند.
