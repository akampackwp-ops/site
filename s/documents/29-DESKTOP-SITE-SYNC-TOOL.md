# نرم‌افزار دسکتاپ همگام‌سازی چند سایت — سند تحویل

## هدف و تصمیم‌های قطعی مالک
برنامه دسکتاپ ویندوزی شبیه GitHub Desktop، نه داشبورد وب. تمام سایت‌ها در یک پنجره و به شکل تب‌های جداگانه دیده می‌شوند. با انتخاب تب یک سایت، تغییرات همان سایت نمایش داده می‌شود و کاربر از همان‌جا Compare، Push یا Pull را اجرا می‌کند.

- هر سایت تب مستقل دارد؛ برای سایت دوم پنجره یا برنامه جدا لازم نیست.
- مسیر پوشه لوکال، URL عمومی، میزبان، پورت، نوع اتصال، کاربر و مسیر مقصد هاست از تنظیمات تعیین می‌شوند.
- تعداد سایت‌ها و مقصدها محدود نیست؛ افزودن سایت جدید بدون تغییر کد ممکن است.
- نام پوشه، سایت، دامنه و مسیرها مثال‌اند و نباید hard-code شوند.
- فایل و داده دیتابیس هر دو باید مدیریت شوند.
- Push/Pull دوطرفه و همراه preview و تأیید باشند.
- برنامه مستقل دسکتاپ است و نباید فایل‌های برنامه وب Kaveh AI را تغییر دهد.

## وضعیت مراحل
نقشه کامل ۳۰ مرحله در `desktop-sync/docs/ROADMAP.md` ثبت شده است.
- مرحله ۰: اسکلت Electron.
- مرحله ۱: پروفایل سایت و تب‌ها.
- مرحله ۲: اعتبارسنجی و schema version 2.
- مرحله ۳: چرخه عمر credential با safeStorage.
- مرحله ۴: قواعد exclude/protected برای هر پروفایل و schema version 3.
- مرحله ۵: اسکن لوکال و manifest با SHA-256؛ ۶ آزمون Node.js موفق.
- مرحله ۶: بررسی اتصال SFTP با SHA-256 host-key pinning؛ آزمون‌های mock افزوده شده‌اند و تست واقعی هاست باقی است.
- مرحله ۷: اتصال آزمایشی FTPS صریح با TLS 1.2+ و اعتبارسنجی گواهی؛ FTP ساده مسدود شده است.
- مرحله ۸: اسکن ریموت SFTP/FTPS و ذخیره manifest مقصد با hash جریانی؛ تست واقعی هاست باقی است.
- مرحله ۹: baseline مشترک و مقایسه سه‌طرفه؛ تست اجرای محلی و GUI ویندوز باقی است.
- مرحله ۱۰: طبقه‌بندی add/modify/delete، تشخیص rename با hash یکتا، تعارض حذف-ویرایش و وضعیت uncomparable؛ تست اجرای محلی و GUI ویندوز باقی است.
- مرحله ۱۱: رابط مرور تغییرات با فیلتر نوع تغییر، جست‌وجوی مسیر و جزئیات baseline/لوکال/هاست؛ تست GUI ویندوز و کارایی داده حجیم باقی است.
- مرحله ۱۲: Transfer Plan فقط‌خواندنی از مقایسه تازه، شامل upload/download/delete/rename، hash منبع و precondition مقصد؛ عملیات مخرب علامت‌گذاری شده و اجرای واقعی غیرفعال است. مقصد موجود بدون hash معتبر رد می‌شود و preview پس از اسکن/compare جدید باطل می‌شود. تست‌های واحد نوشته شده‌اند اما هنوز اجرا نشده‌اند.
- مرحله ۱۳: نمایش مسیر، جهت، اندازه، hashها و شناسه هر عملیات؛ انتخاب مستقل عملیات مخرب و تأیید native در Main با انصراف پیش‌فرض. رسید تأیید در حافظه، محدود به fingerprint/شناسه‌های همان طرح و با اعتبار ۱۰ دقیقه است؛ با اسکن، baseline، تغییر پروفایل/کلید میزبان یا dry-run جدید باطل می‌شود. تأیید هیچ فایلی را تغییر نمی‌دهد و اجرای واقعی غیرفعال است. تست‌های واحد نوشته شده‌اند اما هنوز اجرا نشده‌اند.
- مرحله ۱۴: Backup از مقصد عملیات مخرب تأییدشده؛ فایل‌های لوکال و ریموت در مخزن خصوصی userData ذخیره و hash آن‌ها مجدداً بررسی می‌شود؛ شکست نشست را failed می‌کند و فایل اصلی تغییر نمی‌کند.
- مرحله ۱۵: اجرای Push کنترل‌شده با انتقال دسته‌ای، بررسی hash مقصد، Backup و تأیید مخرب؛ شکست باعث توقف ادامه و گزارش partial می‌شود.
- مرحله ۱۶: اجرای Pull کنترل‌شده با دریافت stream به فایل موقت انحصاری، بررسی hash، Backup محلی و تأیید مخرب؛ حذف و rename محلی فقط با precondition معتبر انجام می‌شود.
- مرحله ۱۷: راستی‌آزمایی انتقال با اسکن تازه هر دو سمت، تطبیق SHA-256 فایل‌های managed و ثبت baseline جدید؛ baseline قبلی در فایل جداگانه حفظ می‌شود.
- مرحله ۱۸: تاریخچه عملیات و خطاها به‌صورت محلی و تفکیک‌شده برای هر سایت ذخیره می‌شود؛ حداکثر ۵۰۰ رویداد نگهداری می‌شود.
- مرحله ۱۹: بازیابی کنترل‌شده از نشست Backup با بررسی hash و post-state مقصد؛ نشست‌های قدیمی و عملیات rename عمداً پشتیبانی نمی‌شوند.
- مرحله ۲۰: قرارداد OpenAPI 3.1 برای API داده نسخه ۱؛ فقط طراحی و آزمون ساختاری انجام شده و هیچ endpoint سمت سایت فعال نشده است.
- مرحله ۲۱: مدیریت محلی کلید API مستقل هر سایت با safeStorage و قرارداد auth/status/rotation/confirm/revoke؛ صدور اولیه از پنل سایت است و endpoint اجرایی سمت سایت هنوز وجود ندارد.
- مرحله ۲۲: صف پایدار رمزگذاری‌شده outbox/inbox، idempotency key ثابت، recovery و cursor acknowledgement؛ هیچ انتقال داده واقعی یا endpoint سرور فعال نشده است.
- مرحله ۲۳: API client فقط‌خواندنی HTTPS، discovery مجموعه‌ها، انتخاب collectionهای مجاز و دریافت صفحه به Inbox رمزگذاری‌شده با preview؛ هنوز local DB apply و API write فعال نیست.
- مرحله ۲۴: موتور pure برای مقایسه baseline/local/remote رکوردها، تشخیص ویرایش همزمان، create conflict، delete-vs-modify و tombstoneهای معتبر؛ physical delete و merge خودکار فعال نیست. اتصال به local DB پس از migration مراحل ۲۵/۲۶ انجام می‌شود.
- مرحله ۲۵: SQLite محلی نسخه‌دار با migration checksumدار، Backup و rollback اتمیک، safeStorage برای baseline و جداسازی پروفایل‌ها.
- مرحله ۲۶: UI وضعیت دیتابیس و preview فقط‌خواندنی Inbox؛ اعمال داده و cursor advance غیرفعال.
- مرحله ۲۷: پنج تست یکپارچه recovery، retry/idempotency، claim هم‌زمان، conflict، tombstone و backup/rollback؛ CI گزارش ۱۸۵ تست موفق.
- مرحله ۲۸: پاک‌سازی متن/ساختار/خطا پیش از ثبت تاریخچه، جلوگیری از ذخیره secret در summary و تست‌های امنیتی؛ بررسی Electron/Windows و تست نفوذ دستی باقی است.

## فایل‌های اصلی
- `src/main.js`: پنجره، IPC، ذخیره پروفایل، migration و safeStorage.
- `src/profile-validation.js`: اعتبارسنجی پروفایل.
- `src/credential-manager.js`: چرخه عمر credential.
- `src/path-policy.js`: قواعد پیش‌فرض و سفارشی مسیر.
- `src/local-scanner.js`: اسکن محلی و تولید manifest.
- `src/remote-scanner.js`: اسکن فقط‌خواندنی مقصد و تولید manifest ریموت.
- `src/three-way-compare.js`: ایجاد baseline مشترک، مقایسه سه‌طرفه و طبقه‌بندی تغییرات/rename.
- مرحله ۱۷ در `src/main.js` و `src/renderer/app.js`: اسکن تازه دو سمت، قفل پروفایل، راستی‌آزمایی hash و ثبت baseline جدید با نگهداری baseline قبلی.
- `src/transfer-plan.js`: تبدیل نتیجه compare تازه به طرح انتقال dry-run؛ هیچ انتقال واقعی انجام نمی‌دهد.
- `src/transfer-approval.js`: اعتبارسنجی fingerprint و انتخاب شناسه عملیات مخرب برای تأیید مستقل.
- `src/backup-manager.js`: ساخت Backup plan، کپی امن فایل محلی/ریموت، بررسی SHA-256 و ثبت manifest نشست.
- `src/rollback-manager.js`: فهرست نشست‌های Backup و بازیابی کنترل‌شده با بررسی post-state.
- `contracts/site-sync-v1.openapi.json`: قرارداد ماشین‌خوان API داده نسخه ۱ و چرخه عمر احراز هویت.
- `src/api-key-manager.js`: اعتبارسنجی، رمزگذاری و بررسی سلامت کلید API هر پروفایل.
- `src/data-sync-store.js`: outbox/inbox رمزگذاری‌شده، idempotency و cursor durable.
- `src/site-api-client.js`: HTTP client امن و فقط‌خواندنی برای API نسخه ۱.
- `src/data-sync-selection.js`: اعتبارسنجی انتخاب collectionهای قابل دریافت.
- `src/data-conflict.js`: مقایسه سه‌طرفه رکوردها و طبقه‌بندی conflict و tombstone.
- `test/data-conflict.test.js`: تست create/update/delete conflict، missing record و tombstone.
- `test/data-sync-store.test.js`: تست restart recovery، retry و inbox ordering.
- `test/site-api-client.test.js`: HTTPS، bearer header، redirect، response limit، version و allowlist.
- `test/data-sync-selection.test.js`: انتخاب collectionهای pull-enabled و رد allowlist نامعتبر.
- `test/api-key-manager.test.js`: تست ذخیره‌سازی امن کلیدهای API.
- `test/data-api-contract.test.js`: آزمون ساختار قرارداد، endpointها، محدودیت‌ها و revision/idempotency.
- مستند مرحله ۱۴: `desktop-sync/docs/STAGE-14-BACKUP.md`.
- مستند مرحله ۱۳: `desktop-sync/docs/STAGE-13-DESTRUCTIVE-APPROVAL.md`.
- رابط مرحله ۱۱ در `src/renderer/app.js` و `src/renderer/styles.css` پیاده‌سازی شده است.
- `src/sftp-connection.js`: اتصال SFTP، بررسی fingerprint و تست دسترسی مسیر مقصد.
- `src/preload.js`: API محدود Renderer.
- `src/renderer/index.html`, `app.js`, `styles.css`: رابط برنامه.
- `test/profile-validation.test.js`, `test/credential-manager.test.js`, `test/path-policy.test.js`, `test/local-scanner.test.js`, `test/sftp-connection.test.js`, `test/remote-scanner.test.js`, `test/three-way-compare.test.js`, `test/transfer-plan.test.js`, `test/transfer-approval.test.js`, `test/backup-manager.test.js`: آزمون‌های واحد؛ مرحله ۱۴ اعتبار تأیید، مسیر و hash مقصد، Backup محلی/ریموت و شکست امن نشست را پوشش می‌دهد.
- مستندات مراحل در `desktop-sync/docs/STAGE-XX-*.md`؛ مرحله ۵: `STAGE-05-LOCAL-SCANNER.md`.

## اسکن محلی مرحله ۵
- در تب هر سایت، اسکن پوشه لوکال اجرا و آخرین manifest در userData ذخیره می‌شود.
- مسیرهای manifest نسبی هستند؛ فایل‌های managed با SHA-256 جریانی hash می‌شوند.
- protected فقط metadata دارد و excludedها حذف می‌شوند.
- symlinkها دنبال نمی‌شوند؛ فایل‌های در حال تغییر و اسکن ناقص پذیرفته نمی‌شوند.
- سقف پیش‌فرض اسکن ۱۰۰٬۰۰۰ فایل است.
- ۶ آزمون Scanner در Node.js v22.16.0/Linux موفق؛ تست native Windows باقی است.

## اتصال SFTP مرحله ۶
- وابستگی `ssh2@1.17.0` اضافه شده است.
- رمز از safeStorage فقط در Main خوانده می‌شود و به Renderer برنمی‌گردد.
- اولین handshake به‌علت نبود fingerprint تأییدشده رد می‌شود؛ UI fingerprint را نمایش می‌دهد.
- کاربر باید آن را از منبع مستقل هاست بررسی و سپس صریحاً تأیید کند.
- Main فقط fingerprint موقت دریافت‌شده از همان اتصال/پروفایل/میزبان/پورت را می‌پذیرد.
- fingerprint در پروفایل ذخیره می‌شود؛ تغییر کلید میزبان اتصال را متوقف می‌کند.
- تست موفق فقط دسترسی به فهرست مسیر ریشه ریموت را بررسی می‌کند؛ هنوز اسکن یا انتقال فایل انجام نمی‌شود.
- آزمون‌های mock برای کلید جدید، کلید منطبق، mismatch، fingerprint و نبود رمز در مجموعه CI اجرا می‌شوند؛ تست واقعی هاست و GUI ویندوز باقی است.

## اتصال FTPS مرحله ۷
- وابستگی `basic-ftp@6.2.6` برای FTPS اضافه شده است.
- فقط Explicit FTPS روی TLS پشتیبانی می‌شود؛ implicit FTPS هنوز پشتیبانی نمی‌شود.
- اعتبارسنجی گواهی با rejectUnauthorized اجباری، SNI و حداقل TLS 1.2 انجام می‌شود.
- FTP بدون رمزنگاری در پروفایل جدید رد شده و گزینه آن از رابط حذف شده است؛ پروفایل قدیمی FTP باید ویرایش و به SFTP یا FTPS تبدیل شود.
- تست اتصال فقط login و list مسیر مقصد را انجام می‌دهد و فایل‌ها را تغییر نمی‌دهد.
- آزمون‌های mock برای موفقیت، نبود رمز، رد گواهی، timeout و جلوگیری از FTP افزوده شده‌اند؛ تست واقعی روی هاست و Windows باقی است.

## اسکن ریموت مرحله ۸
- `remote-scanner.js` فایل‌های مقصد را به‌صورت بازگشتی و فقط‌خواندنی فهرست می‌کند.
- فایل‌های managed به‌صورت stream hash می‌شوند؛ protected فقط metadata دارد؛ excludedها پیمایش نمی‌شوند؛ symlinkها دنبال نمی‌شوند.
- SFTP بدون host-key pinning و FTPS بدون TLS معتبر رد می‌شوند.
- manifest ریموت جدا از manifest لوکال در userData ذخیره می‌شود؛ شکست اسکن manifest قبلی را حفظ می‌کند.
- UI خلاصه تعداد و حجم فایل‌ها را نمایش می‌دهد؛ هیچ انتقال/حذف/overwrite در این مرحله فعال نیست.
- تست GUI ویندوز و هاست staging واقعی هنوز اجرا نشده است.

## Backup محلی و ریموت مرحله ۱۴
- دکمه Backup فقط پس از تأیید native عملیات مخرب فعال می‌شود.
- مقصد فایل overwrite/delete و مسیر قدیمی rename در دو سمت محلی و ریموت خوانده و در پوشه خصوصی `userData/site-sync-data/backups/` ذخیره می‌شود.
- SFTP با host-key pinning و FTPS با TLS معتبر استفاده می‌شوند؛ هیچ فایل Backup روی هاست نوشته نمی‌شود.
- SHA-256 و اندازه حین دریافت و سپس با خواندن مجدد فایل ذخیره‌شده کنترل می‌شوند؛ فایل‌های محلی symlink یا خارج از ریشه واقعی پذیرفته نمی‌شوند.
- manifest نشست به‌صورت اتمیک به‌روزرسانی می‌شود؛ شکست Backup به نشست failed می‌انجامد و هیچ فایل اصلی/ریموت تغییر نمی‌کند.
- پس از پایان، fingerprint طرح و رسید تأیید دوباره بررسی می‌شوند؛ اجرای واقعی همچنان غیرفعال است.
- مجموعه ۹۸ آزمون Node.js در GitHub Actions موفق شد؛ GUI ویندوز و هاست staging باقی است.

## اجرای Push مرحله ۱۵
- اجرای Push از پنجره native با گزینه پیش‌فرض انصراف تأیید می‌شود؛ Renderer فقط شناسه پروفایل و fingerprint طرح را ارسال می‌کند.
- Main طرح را از manifestها دوباره می‌سازد و قبل از اجرا fingerprint را تطبیق می‌دهد.
- عملیات Push در بسته‌های حداکثر ۲۵تایی اجرا می‌شوند؛ پس از خطا ادامه متوقف و وضعیت partial گزارش می‌شود. اجرای هم‌زمان برای هر پروفایل قفل است و اسکن/ویرایش همان سایت تا پایان Push مسدود می‌شود.
- upload و rename منبع محلی را با SHA-256 دوباره بررسی می‌کنند؛ symlink و مسیر خارج از ریشه رد می‌شوند.
- عملیات مخرب فقط با تأیید مستقل و Backup کامل و سالم همان شناسه‌ها و fingerprint اجرا می‌شوند؛ فایل‌های Backup پیش از اجرا مجدداً hash می‌شوند.
- SFTP با host-key pinning و FTPS با TLS معتبر؛ hash مقصد درست پیش از overwrite/delete/rename دوباره بررسی می‌شود. والدهای مقصد از نظر symlink و نوع پوشه بررسی می‌شوند و فایل‌های موقت Push از اسکن بعدی خارج‌اند.
- upload به فایل موقت ریموت انجام می‌شود و پس از جایگزینی، hash و اندازه فایل مقصد مجدداً بررسی می‌شود.
- حداکثر یک retry برای خطای transient شبکه؛ هیچ conflict یا protected خودکار اعمال نمی‌شود.
- پس از موفقیت یا شکست، رسیدهای حافظه‌ای باطل می‌شوند؛ baseline خودکار تغییر نمی‌کند و اسکن مجدد هر دو سمت لازم است.
- مجموعه آزمون Node.js پروژه در GitHub Actions روی Node.js 22 اجرا شد: ۹۸ موفق، صفر ناموفق؛ تست واقعی هاست staging، قطع شبکه و GUI ویندوز باقی است.

## پیش‌نمایش و تأیید عملیات مخرب مرحله ۱۳
- هر عملیات با مسیر، جهت، اندازه، شناسه، SHA-256 منبع و hash مورد انتظار مقصد نمایش داده می‌شود.
- برای هر عملیات مخرب checkbox مستقل وجود دارد؛ تأیید در پنجره native سیستم انجام می‌شود و گزینه پیش‌فرض انصراف است.
- Main طرح را دوباره محاسبه و fingerprint و شناسه عملیات انتخاب‌شده را اعتبارسنجی می‌کند.
- رسید تأیید فقط در حافظه Main، با انقضای ۱۰ دقیقه و محدود به همان fingerprint/شناسه‌ها نگهداری می‌شود.
- اسکن مجدد، baseline، تغییر پروفایل یا host key و ساخت طرح جدید تأیید قبلی را باطل می‌کند.
- تأیید صرفاً برای مراحل بعد ثبت می‌شود؛ هیچ فایل یا مقصدی تغییر نمی‌کند و اجرای واقعی غیرفعال است.
- تست‌های واحد نوشته شده‌اند اما اجرا نشده‌اند؛ تست native dialog و GUI ویندوز باقی است.

## Transfer Plan و dry-run مرحله ۱۲
- دکمه ساخت طرح، از Main یک compare تازه با scope fingerprint جاری می‌گیرد و سپس عملیات پیشنهادی را محاسبه می‌کند.
- عملیات upload/download، delete و rename در جهت Push/Pull نمایش داده می‌شوند؛ هر مورد hash منبع و hash مورد انتظار مقصد دارد.
- حذف، rename و overwrite مخرب علامت‌گذاری می‌شوند و برای مراحل بعد تأیید جداگانه لازم دارند.
- conflict، protected، uncomparable، تغییرات همسان و hash نامعتبر از عملیات حذف شده و علت آن‌ها نمایش داده می‌شود.
- هیچ انتقال یا حذف واقعی اجرا نمی‌شود؛ خروجی `executionEnabled: false` دارد.
- تست‌های واحد مرحله ۱۲ نوشته شده‌اند اما در این محیط اجرا نشده‌اند؛ تست Electron/GUI ویندوز باقی است.

## رابط مرور تغییرات مرحله ۱۱
- فیلترهای همه، تعارض، افزودن، ویرایش، حذف، تغییر نام، protected و uncomparable در دسترس‌اند.
- جست‌وجو مسیرها و نوع تغییر را فیلتر می‌کند.
- جزئیات baseline، لوکال و هاست در سه ستون شامل وضعیت، اندازه، زمان تغییر و SHA-256 نمایش داده می‌شوند.
- حداکثر ۵۰۰ نتیجه پس از فیلتر رندر می‌شود؛ تعداد کل نتایج اعلام می‌شود.
- داده‌ها با textContent نمایش داده می‌شوند و این صفحه هیچ عملیات تغییردهنده‌ای انجام نمی‌دهد.
- اعتبارسنجی نحوی JavaScript رابط با `new Function` موفق بوده؛ اجرای Electron/GUI ویندوز و آزمون کارایی داده حجیم هنوز انجام نشده است.

## طبقه‌بندی تغییرات مرحله ۱۰
- عملیات فایل به add/modify/delete/rename تفکیک می‌شوند.
- حذف یک سمت در برابر ویرایش سمت دیگر conflict است.
- rename فقط با hash یکتای یکسان در مسیر قدیمی و جدید تشخیص داده می‌شود؛ مقصدهای متفاوت conflict هستند.
- hash ناموجود برای فایل managed به وضعیت uncomparable می‌رود؛ hash نامعتبر رد می‌شود.
- نبود baseline با baseline-missing مشخص می‌شود و از حدس‌زدن تغییرات جلوگیری می‌کند.
- این مرحله فقط گزارش تولید می‌کند و هیچ فایل را تغییر نمی‌دهد.

## مقایسه سه‌طرفه مرحله ۹
- baseline مشترک فقط با تأیید صریح کاربر و پس از یکسان بودن hash فایل‌های managed دو سمت ثبت می‌شود.
- تغییرات نسبت به baseline به وضعیت‌های بدون تغییر، فقط لوکال، فقط هاست، تغییر یکسان، تعارض و محافظت‌شده تقسیم می‌شوند.
- فایل‌های protected مانع baseline نمی‌شوند، اما همیشه از اعمال خودکار خارج می‌مانند.
- تغییر تنظیمات اتصال/مسیر، fingerprint محدوده را عوض می‌کند و اسکن مجدد را الزامی می‌سازد.
- baseline موجود در این مرحله قابل بازنویسی نیست؛ مقایسه فقط‌خواندنی است.

## قواعد مسیر مرحله ۴
- Exclude از مدیریت/اسکن/انتقال آینده خارج می‌کند.
- Protected قابل شناسایی است اما overwrite/delete آن ممنوع است.
- قواعد پیش‌فرض .git، node_modules، cache، temp، backup و فایل‌های سیستمی را exclude می‌کنند.
- .env، secrets، private، کلیدهای خصوصی و فایل‌های credential/secret محافظت می‌شوند.
- قواعد پیش‌فرض قابل حذف نیستند؛ قواعد سفارشی هر سایت در دو فهرست چندخطی وارد می‌شوند.
- patternها مسیر نسبی امن هستند و traversal رد می‌شود.
- Scanner مرحله ۵ ساخته شده و policy را اعمال می‌کند.

## ذخیره‌سازی و امنیت
پروفایل‌ها و رمزها خارج از Repository در userData برنامه ذخیره می‌شوند. پروفایل‌ها schema version 4 و مخزن رمزها schema version 3 دارند. رمز خام به Renderer بازگردانده نمی‌شود. safeStorage به backend سیستم‌عامل و حساب کاربر وابسته است. نسخه جدیدتر یا JSON خراب بدون overwrite خودکار رد می‌شود.

## محدودیت فعلی
اسکن محلی/ریموت، SFTP/FTPS، Compare، Transfer Plan، تأیید مخرب، Backup و اجرای کنترل‌شده Push/Pull در مراحل ۵ تا ۱۶ پیاده‌سازی شده‌اند. مجموعه آزمون‌های Node.js در GitHub Actions موفق است. تست Electron/GUI و safeStorage واقعی روی ویندوز و اجرای واقعی روی هاست staging باقی است؛ همگام‌سازی دیتابیس در مراحل ۲۰ تا ۲۶ انجام می‌شود.

## قدم بعدی
مرحله ۲۵: migration نسخه‌بندی‌شده دیتابیس؛ schema محلی برای baseline رکوردها، revisionها و tombstoneها با migration اتمیک و rollback امن طراحی شود.

## قواعد ادامه توسعه
- قبل از هر تغییر، آخرین main و محتوای فایل‌ها را مجدداً دریافت کنید.
- مستندات و کد باید در همان commit هماهنگ باشند.
- بین تصمیم مالک، کد پیاده‌سازی‌شده و تست اجراشده تفاوت بگذارید.
- هیچ رمز، token، کلید SSH یا فایل config واقعی به Git commit نشود.
- هیچ حذف یا overwrite بدون backup و تأیید جداگانه انجام نشود.
- انتقال واقعی تا تکمیل preview، backup، تأیید، conflict detection و verification فعال نشود.
- ابتدا روی یک پروژه آزمایشی غیرحیاتی و هاست staging تست شود.


## اجرای Pull مرحله ۱۶
- Pull عملیات download، delete-local و rename-local را از روی Transfer Plan تازه و fingerprint تأییدشده اجرا می‌کند.
- فایل ریموت پیش از دریافت با hash و اندازه بررسی می‌شود؛ محتوا به فایل موقت همان پوشه local stream شده و پس از بررسی hash، مقصد محلی دوباره کنترل و فایل جایگزین می‌شود.
- مجوز فایل قبلی حفظ و برای فایل جدید مجوز محدود اعمال می‌شود؛ فایل موقت در شکست پاک و در اسکن‌های بعدی exclude است.
- delete-local فقط پس از تأیید نبودن فایل ریموت و تطبیق hash مقصد محلی انجام می‌شود؛ rename-local نیز hash فایل ریموت و فایل قدیمی local و خالی بودن مقصد را کنترل می‌کند.
- overwrite/delete/rename محلی نیازمند تأیید مجزا و Backup کامل محلی از همان عملیات است؛ فایل‌های Backup درست پیش از اجرا مجدداً hash می‌شوند.
- اتصال SFTP با host-key pinning و FTPS با TLS معتبر است؛ adapter Pull فقط خواندن ریموت را در اختیار دارد.
- هر بسته حداکثر ۲۵ عملیات، حداکثر یک retry transient و توقف در اولین شکست؛ نتیجه partial ثبت می‌شود. Push/Pull هم‌زمان برای هر پروفایل قفل مشترک دارند.
- baseline خودکار تغییر نمی‌کند؛ پس از Pull هر دو سمت باید دوباره اسکن و مقایسه شوند.
- مجموعه آزمون‌های Node.js در GitHub Actions پس از مرحله ۱۹ موفق است؛ تست GUI ویندوز و هاست staging باقی است.



## مرحله ۱۹ — بازیابی و Rollback کنترل‌شده
- نشست‌های Backup هر سایت از مخزن محلی فهرست می‌شوند؛ Renderer فقط شناسه نشست را ارسال می‌کند.
- Backup manifestهای جدید action، مسیر مقصد پس از عملیات و وضعیت/hash مورد انتظار مقصد را نگهداری می‌کنند.
- بازیابی فقط برای نشست کامل و عملیات upload/download/delete با متادیتای کامل فعال است. نشست‌های قدیمی فاقد متادیتا و عملیات rename به‌صورت یکپارچه رد می‌شوند.
- پیش از restore، فایل Backup مجدداً SHA-256 و اندازه‌اش بررسی می‌شود؛ مقصد فعلی نیز باید دقیقاً با post-state ثبت‌شده مطابقت کند.
- فایل محلی با فایل موقت و rename اتمیک و فایل ریموت با adapter امن SFTP/FTPS بازیابی می‌شود.
- تأیید native لازم است؛ در خطا ادامه عملیات متوقف می‌شود و موارد موفق قبلی خودکار معکوس نمی‌شوند.
- فایل‌های جدید: `desktop-sync/src/rollback-manager.js`, `desktop-sync/test/rollback-manager.test.js`, `desktop-sync/docs/STAGE-19-ROLLBACK.md`.


## مرحله ۲۰ — قرارداد API داده
- قرارداد ماشین‌خوان: `desktop-sync/contracts/site-sync-v1.openapi.json` (OpenAPI 3.1).
- مستند طراحی: `desktop-sync/docs/STAGE-20-API-CONTRACT.md`.
- آزمون ساختاری: `desktop-sync/test/data-api-contract.test.js`.
- مسیرهای قرارداد: capabilities، collections، خواندن رکوردها با cursor، preview بدون نوشتن و apply اتمیک.
- داده‌ها با collectionهای منطقی allowlist‌شده و schema اختصاصی تعریف می‌شوند؛ هیچ جدول یا SQL خام در قرارداد افشا نمی‌شود.
- هر رکورد شناسه پایدار و revision opaque دارد؛ هر write با expectedRevision و Idempotency-Key تعریف شده است.
- سقف قرارداد: ۲۰۰ رکورد در صفحه، ۱۰۰ operation در batch، ۱ MiB برای رکورد و ۵ MiB برای درخواست.
- API سمت سایت، احراز هویت، outbox/inbox و عملیات واقعی هنوز پیاده‌سازی نشده‌اند. مراحل ۲۱ و ۲۲ پیش‌نیاز اجرای واقعی هستند.


## مرحله ۲۱ — احراز هویت API و مدیریت کلید
- سند: desktop-sync/docs/STAGE-21-API-AUTH.md.
- کلید مستقل هر سایت با قالب ssk_ و ۲۵۶ بیت entropy؛ صدور اولیه فقط از پنل مدیریتی سایت و نمایش یک‌باره secret.
- ماژول desktop-sync/src/api-key-manager.js کلید را با safeStorage رمز می‌کند و fingerprint را پس از decrypt بررسی می‌کند.
- فایل مستقل api-keys.enc.json در userData؛ secret و ciphertext به Renderer برگردانده نمی‌شوند.
- UI هر تب امکان ذخیره، جایگزینی و حذف محلی کلید را دارد؛ HTTPS و تأیید native اجباری‌اند.
- حذف محلی به معنی revoke سمت سرور نیست؛ endpointهای status/rotate/confirm/revoke فقط در OpenAPI تعریف شده‌اند و پیاده‌سازی سرور باقی است.
- چرخش امن دو مرحله‌ای: ذخیره کلید جدید پیش از confirmation و revoke کلید قبلی پس از تأیید موفق؛ grace period حداکثر ۲۴ ساعت.
- آزمون manager: قالب کلید، رمزگذاری، تفکیک سایت‌ها، جایگزینی، حذف، خرابی ciphertext و عدم دسترسی safeStorage.


## مرحله ۲۲ — صف پایدار داده و Idempotency
- سند: desktop-sync/docs/STAGE-22-DATA-QUEUE.md.
- ماژول desktop-sync/src/data-sync-store.js فایل صف مستقل هر پروفایل را با safeStorage رمزگذاری می‌کند.
- Outbox: batch UUID، Idempotency-Key ۲۵۶ بیتی ثابت، payload hash، claim/lease، retry و recovery بعد از restart.
- Inbox: اعتبارسنجی صفحه‌ها، deduplication، snapshotRevision و cursor؛ cursor فقط پس از acknowledge صفحه اعمال‌شده جلو می‌رود.
- payload خام در فایل صف ذخیره نمی‌شود؛ IPC فقط summary غیرمحرمانه را برمی‌گرداند.
- هیچ درخواست شبکه، apply واقعی یا SQL write در مرحله ۲۲ اجرا نمی‌شود.
- تست‌های واحد شامل retry، restart، conflict، duplicate page، cursor ordering، encryption، corruption و concurrent enqueue است.


## مرحله ۲۳ — همگام‌سازی انتخابی داده‌ها
- سند: `desktop-sync/docs/STAGE-23-SELECTIVE-DATA-SYNC.md`.
- API client فقط GET اجرا می‌کند و token را در Bearer header می‌فرستد؛ HTTPS، origin، redirect، timeout، response size، JSON و API version کنترل می‌شوند.
- مجموعه‌ها از endpoint discovery می‌آیند؛ کاربر فقط collectionهای pull-only یا bidirectional را انتخاب می‌کند.
- انتخاب‌ها per-profile ذخیره می‌شوند. صفحه‌های دریافتی در Inbox رمزگذاری‌شده مرحله ۲۲ نگهداری و خلاصه حداکثر ۲۰ رکورد در UI preview می‌شود.
- صفحه pending تا اعمال محلی و acknowledge باقی می‌ماند؛ در این مرحله API write، SQL/local DB write و cursor advance انجام نمی‌شود.
- endpointهای server-side هنوز در پروژه سایت پیاده‌سازی نشده‌اند؛ تست واقعی staging و GUI ویندوز باقی است.


## مرحله ۲۵ — migration نسخه‌بندی‌شده دیتابیس محلی
- سند: desktop-sync/docs/STAGE-25-DATABASE-MIGRATIONS.md.
- src/data-database.js با ماژول داخلی node:sqlite دیتابیس محلی userData/site-sync-data/data-state.sqlite را می‌سازد و migrationها را قبل از فعال‌شدن IPC اجرا می‌کند.
- این SQLite فقط مخزن وضعیت/metadata همگام‌سازی برنامه است؛ دیتابیس WordPress یا MySQL سایت نیست و هیچ SQL روی هاست اجرا نمی‌شود.
- جدول schema_migrations نسخه، نام، checksum و زمان را ثبت می‌کند؛ checksum ناسازگار، ترتیب گسسته، schema ناشناخته و نسخه جدیدتر رد می‌شوند.
- migration نسخه ۱: record_baselines, data_cursors, data_conflicts.
- migration نسخه ۲: record_tombstones و indexهای لازم.
- هر migration با BEGIN IMMEDIATE و COMMIT اجرا می‌شود؛ خطا با ROLLBACK برمی‌گردد.
- قبل از هر migration روی دیتابیس موجود، فایل SQLite بسته و نسخه پیشین در database-backups/ با نام یکتا و مجوز محدود کپی می‌شود. Backupها خودکار پاک نمی‌شوند. دیتابیس تازه بدون Backup اولیه ساخته می‌شود.
- محتوای رکوردهای active در record_baselines با safeStorage رمزگذاری می‌شود؛ fingerprint canonical JSON هنگام خواندن بررسی می‌شود. نبود safeStorage یا خرابی ciphertext باعث fail closed است.
- profile_key به‌صورت SHA-256 شناسه پروفایل ذخیره می‌شود. حذف پروفایل، baseline/cursor/conflict/tombstone همان پروفایل را از SQLite پاک می‌کند.
- storeBaselinePage تراکنشی است و tombstone را با revision و deletedAt در جدول مستقل نگهداری می‌کند؛ این تابع هنوز به دریافت Inbox متصل نشده است.
- تست‌های محلی Node 22.16: ۹ تست موفق، صفر خطا؛ شامل migration fresh/restart، ارتقای v1 به v2، Backup پیش از ارتقا، rollback شکست، checksum mismatch، رمزگذاری و جداسازی پروفایل.
- Node node:sqlite در نسخه ۲۲ experimental warning دارد؛ Electron 35 روی Windows باید در smoke test بررسی شود. تست GUI ویندوز و staging واقعی انجام نشده‌اند.
- هیچ local DB apply، cursor advance، API write یا تغییر دیتابیس سایت در این مرحله فعال نیست.

## قدم بعدی
مرحله ۲۸: سخت‌سازی امنیت، لاگ و حفاظت از داده حساس؛ بازبینی IPC، مسیرها، رمزنگاری، redaction، permissionها، dependencyها و رفتار fail-closed.


## مرحله ۲۶ — UI مدیریت دیتابیس و پیش‌نمایش تغییرات داده
- سند: desktop-sync/docs/STAGE-26-DATA-DATABASE-UI.md.
- در UI هر سایت، وضعیت SQLite محلی و صف‌های Inbox/Outbox نمایش داده می‌شود: schema version، baseline count، tombstone count، unresolved conflict count، cursor metadata و pending/queued counts.
- فایل src/data-preview.js تابع pure برای preview صفحه remote در برابر baseline است؛ نتیجه read-only و بدون apply/physical delete است.
- IPCهای data-db:overview و data-db:preview-page فقط profileId و collection را می‌پذیرند. Main انتخاب collection، وجود پروفایل و pending Inbox را بررسی می‌کند.
- lookup baseline فقط برای record IDهای همان صفحه و با query پارامتری انجام می‌شود؛ سقف صفحه ۲۰۰ رکورد است.
- طبقه‌بندی remote-only-change، remote-only-create، unchanged و conflict با revision opaque نمایش داده می‌شود؛ tombstone حذف منطقی است.
- رکورد غایب در صفحه pagination حذف تلقی نمی‌شود؛ تنها tombstone صریح به‌عنوان حذف منطقی گزارش می‌شود.
- پیش‌نمایش محتوای هر رکورد در UI تا ۱۲۰۰ کاراکتر محدود است و با textContent نمایش داده می‌شود.
- هیچ baseline جدیدی ذخیره نمی‌شود، Inbox acknowledge نمی‌شود، API apply انجام نمی‌شود، cursor جلو نمی‌رود و دیتابیس WordPress/MySQL تغییر نمی‌کند.
- مقایسه از baseline به‌عنوان وضعیت قبلی و local side برابر baseline استفاده می‌کند تا فقط delta سایت قابل نمایش باشد؛ این مرحله هنوز دیتابیس واقعی محلی محتوا را ندارد و UI این محدودیت را صریحاً اعلام می‌کند.
- تست‌ها: ۵ تست data-preview و ۱۱ تست data-database؛ CI باید نتیجه نهایی را تأیید کند. GUI واقعی Windows و staging سایت تست نشده‌اند.

## قدم بعدی
مرحله ۲۸: سخت‌سازی امنیت، لاگ و حفاظت از داده حساس؛ بازبینی IPC، مسیرها، رمزنگاری، redaction، permissionها، dependencyها و رفتار fail-closed.


## مرحله ۲۷ — تست یکپارچه، قطعی شبکه، conflict و بازیابی
- سند: desktop-sync/docs/STAGE-27-INTEGRATION-RECOVERY-TESTS.md.
- فایل test/integration-recovery.test.js جریان چندماژولی را با فایل‌سیستم موقت اجرا می‌کند: صف Inbox/Outbox، SQLite baseline/tombstone، preview/conflict و Backup/rollback.
- سناریوی restart در حالی که Inbox pending است، حفظ صفحه رمزگذاری‌شده و cursor ثابت را بررسی می‌کند؛ failure قبل از apply نباید صفحه را acknowledge کند.
- پس از apply موفق شبیه‌سازی‌شده، baseline و tombstone ثبت و سپس cursor با acknowledge جلو می‌رود؛ acknowledge تکراری idempotent است.
- قطع شبکه پس از dispatch، retry با همان Idempotency-Key و claim هم‌زمان batch بررسی می‌شود.
- conflict و delete-vs-modify با revisionهای opaque باید conflict بمانند.
- Backup محلی hash-verify و rollback انجام می‌شود؛ تغییر دستی فایل مقصد مانع overwrite می‌شود.
- تست‌ها فقط از mock safe-storage adapter و داده ساختگی استفاده می‌کنند؛ هیچ اتصال به production یا staging واقعی وجود ندارد.
- CI نهایی موفق: ۱۸۵ تست واحد و یکپارچه، ۱۸۵ pass، صفر fail؛ PHP syntax check نیز موفق.
- هشدار experimental مربوط به node:sqlite در Node مشاهده شد اما تست‌ها موفق بودند. GUI Electron و safeStorage واقعی Windows و API staging هنوز smoke-test نشده‌اند.

## قدم بعدی
مرحله ۲۸: سخت‌سازی امنیت، لاگ و حفاظت از داده حساس؛ بازبینی IPC، مسیرها، رمزنگاری، redaction، permissionها، dependencyها و رفتار fail-closed.


## سخت‌سازی امنیت و لاگ (مرحله ۲۸)
- `src/security-utils.js` مقادیر credential، Bearer، endpoint و private key را از متن و ساختارهای لاگ پاک می‌کند.
- `src/operation-history.js` قبل از ذخیره summary و خطا را sanitize می‌کند؛ محدودیت تاریخچه و نوشتن اتمیک حفظ شده است.
- تست امنیتی عدم وجود secretهای آزمایشی در فایل history را بررسی می‌کند.
- مرحله بعد: ۲۹، بسته‌بندی نصب ویندوز، به‌روزرسانی و انتشار آزمایشی.


## بسته‌بندی و انتشار آزمایشی (مرحله ۲۹)
- `electron-builder` با NSIS installer و portable برای Windows x64 پیکربندی شد.
- نصب‌کننده per-user است، مسیر نصب قابل انتخاب است و uninstall داده‌های AppData را پاک نمی‌کند.
- Workflow ویندوز در `.github/workflows/desktop-sync-windows.yml` ابتدا تست‌ها را اجرا می‌کند، سپس artifact unsigned می‌سازد یا برای tagهای `desktop-sync-v*` یک Draft Release ایجاد می‌کند.
- امضای کد، timestamp، auto-update runtime و آزمون نصب/ارتقا روی Windows هنوز انجام نشده‌اند؛ نسخه عمومی منتشر نشود تا این موارد بررسی شوند.
- مرحله بعد برای توسعه این محصول تکمیل شده؛ کارهای باقیمانده، تست میدانی و انتشار تأییدشده‌اند، نه ادعای تست موفق در این محیط.


## مرحله ۳۰ — ممیزی نهایی و پذیرش
- توسعه برنامه‌ریزی‌شده تا مرحله ۲۹ تکمیل شده و چک‌لیست پذیرش نهایی در `desktop-sync/docs/STAGE-30-FINAL-ACCEPTANCE.md` ثبت شده است.
- موارد ضروری: نصب و portable ویندوز، safeStorage، اتصال SFTP/FTPS، سناریوهای قطع شبکه و rollback، migration، API staging، بررسی userData و ارتقای نسخه.
- امضای Authenticode و timestamp هنوز پیکربندی نشده؛ auto-update خودکار فعال نیست.
- تعریف workflow ویندوز به معنی اجرای موفق آن یا وجود artifact نیست؛ run موفق باید بررسی شود.
- **نتیجه: توسعه برنامه‌ریزی‌شده تکمیل؛ انتشار عمومی در انتظار آزمون واقعی Windows و staging.**
