# معماری

> **وضعیت سند:** این معماری مربوط به طرح اولیه Electron و مرجع تاریخی است. معماری اجرایی فعلی داخل Kaveh پیاده‌سازی شده؛ برای مسیرها، API، ذخیره‌سازی و محدودیت‌های واقعی به [CMS_INTEGRATION.md](./CMS_INTEGRATION.md) مراجعه کن.


## هدف
برنامه دسکتاپ ویندوزی با پنجره مرکزی و تب مستقل برای هر سایت؛ شبیه GitHub Desktop اما برای همگام‌سازی فایل‌ها و داده‌های برنامه.

## پشته
- Electron برای پنجره دسکتاپ و دسترسی کنترل‌شده به سیستم‌عامل.
- HTML/CSS/JavaScript در renderer.
- ارتباط Renderer و Main فقط از طریق API محدود در preload و IPC معتبر.
- Git برای تاریخچه/نسخه‌بندی اختیاری کد؛ Git جایگزین موتور مقایسه و انتقال فایل و دیتابیس نیست.

## پروفایل سایت
هر پروفایل UUID مستقل دارد: displayName، localRootPath، publicBaseUrl، transport، remoteHost، remotePort، remoteRootPath، remoteUsername، credentialRef، excludePatterns، protectedPatterns و تنظیمات databaseSync. همه مقادیر برای هر سایت مستقل و قابل تنظیم‌اند. هیچ نام سایت، دامنه یا مسیر واقعی hard-code نمی‌شود.

## ذخیره‌سازی و نسخه‌بندی
- فایل‌ها در `app.getPath('userData')/site-sync-data/` قرار دارند و وارد Repository نمی‌شوند.
- `profiles.json` دارای schema version 4 و `secrets.enc.json` دارای schema version 3 است.
- داده‌های پروفایل بدون version یا نسخه‌های 1 تا 3 به version 4 مهاجرت می‌کنند؛ آرایه‌های قواعد مسیر و اثر انگشت کلید میزبان به پروفایل‌های قدیمی اضافه می‌شوند.
- مخزن رمزهای نسخه‌های قبلی به version 3 مهاجرت می‌کند؛ ciphertext رمزگشایی یا در UI افشا نمی‌شود.
- نسخه ناشناخته یا بالاتر از نسخه برنامه، و JSON خراب، باعث توقف امن خواندن/نوشتن می‌شود؛ overwrite خودکار ممنوع است.
- فایل موقت یکتا و rename برای نوشتن اتمیک استفاده می‌شود.

## مدیریت credential (مرحله ۳)
- ماژول `credential-manager.js` منطق رمزگذاری/حذف/بازرمزگذاری را از Electron جدا می‌کند و safeStorage از طریق adapter تزریق می‌شود.
- Renderer فقط وضعیت وجود credential را دریافت می‌کند.
- فیلد رمز خالی در ویرایش یعنی حفظ مقدار قبلی؛ حذف باید با فرمان صریح کاربر انجام شود.
- بازرمزگذاری همه رمزها all-or-nothing است.
- safeStorage به backend سیستم‌عامل و حساب کاربری وابسته است؛ انتقال پروفایل رمزگذاری‌شده به دستگاه/حساب دیگر تضمین نشده است.

## قواعد مسیر (مرحله ۴)
- `path-policy.js` قواعد پیش‌فرض exclude و protected را اعمال می‌کند.
- Exclude یعنی فایل از مدیریت و انتقال کنار گذاشته می‌شود.
- Protected یعنی فایل می‌تواند شناسایی شود، اما overwrite و delete روی آن ممنوع است.
- قواعد پیش‌فرض حساس مثل .env، secrets، private، کلیدهای خصوصی و credentialها قابل حذف از طریق تنظیمات کاربر نیستند.
- قواعد سفارشی هر پروفایل در schema version 3 ذخیره می‌شوند.
- globها فقط مسیر نسبی امن می‌پذیرند؛ absolute path، traversal، control chars و syntax پشتیبانی‌نشده رد می‌شوند.
- هر Scanner و Transfer Adapter باید `getPathDisposition` را پیش از هر عملیات بررسی کند. این الزام هنوز در مرحله ۴ به Scanner متصل نیست؛ Scanner در مرحله ۵ ساخته می‌شود.

## اسکن فایل محلی و manifest (مرحله ۵)
- `local-scanner.js` ریشه canonical شده را پیمایش می‌کند و برای managed files، SHA-256 جریانی می‌سازد.
- manifest فقط مسیرهای نسبی، metadata و hash فایل‌های managed را نگه می‌دارد.
- فایل protected فقط metadata دارد و hash محتوای آن null است؛ excludedها وارد manifest نمی‌شوند.
- پوشه‌های excluded قبل از پیمایش فرزندان prune می‌شوند؛ symlinkها دنبال نمی‌شوند.
- فایل در حین hash باید ثابت بماند؛ تغییر هم‌زمان یا خطای خواندن باعث شکست کل اسکن می‌شود.
- آخرین manifest هر پروفایل بیرون Repository در userData ذخیره می‌شود؛ نام فایل از hash شناسه پروفایل ساخته می‌شود.
- Renderer فقط profile ID را ارسال می‌کند؛ Main مسیر معتبر را از پروفایل می‌گیرد و policy را اعمال می‌کند.
- سقف فعلی ۱۰۰٬۰۰۰ فایل است. اسکن فقط محلی است و هیچ انتقالی انجام نمی‌دهد.

## اتصال SFTP و اعتماد به کلید میزبان (مرحله ۶)
- `sftp-connection.js` از کتابخانه `ssh2` استفاده می‌کند و فقط transport برابر `sftp` را می‌پذیرد.
- کلید میزبان با SHA-256 بررسی می‌شود؛ هیچ اتصال با hostVerifier غیرفعال یا auto-accept انجام نمی‌شود.
- اولین اتصال عمداً رد می‌شود و فقط fingerprint با قالب OpenSSH `SHA256:` به UI برمی‌گردد.
- کاربر باید fingerprint را خارج از برنامه از پنل/پشتیبانی هاست بررسی کند و سپس با تأیید صریح آن را ثبت کند.
- Main فقط fingerprint مشاهده‌شده و موقت همان پروفایل/میزبان/پورت را تا ۵ دقیقه می‌پذیرد؛ UI نمی‌تواند fingerprint دلخواه را ثبت کند.
- fingerprint تأییدشده در پروفایل ذخیره می‌شود. تغییر بعدی کلید باعث رد اتصال و هشدار mismatch می‌شود؛ جایگزینی خودکار کلید وجود ندارد.
- رمز فقط در Main از safeStorage خوانده و به اتصال داده می‌شود؛ به Renderer بازگردانده نمی‌شود.
- بررسی موفق فقط ورود SFTP و امکان فهرست‌کردن مسیر ریشه مقصد را تأیید می‌کند؛ فایل‌ها هنوز اسکن یا منتقل نمی‌شوند.

## اعتبارسنجی پروفایل (مرحله ۲)
- ورودی‌ها در Main و ماژول مستقل `profile-validation.js` اعتبارسنجی می‌شوند؛ Renderer مرجع امنیتی نیست.
- مسیر لوکال باید absolute و موجود باشد؛ سپس با realpath canonical می‌شود.
- تکرار مسیر لوکال و مقصد ریموت رد می‌شود.
- URL عمومی فقط HTTP(S) و بدون اطلاعات ورود پذیرفته می‌شود.

## اجزای منطقی
1. Profile Manager
2. File Scanner و manifest/hash
3. Remote Adapter برای SFTP/FTPS
4. Diff Engine و Conflict Resolver
5. Transfer Planner با dry-run
6. Backup/History و rollback
7. Database Bridge با API اختصاصی

## جریان انتقال
اسکن لوکال و ریموت → مقایسه با آخرین baseline مشترک → تشخیص تغییر و conflict → پیش‌نمایش → backup → تأیید صریح → انتقال دسته‌ای → بررسی نتیجه/hash → ثبت تاریخچه و baseline جدید.

## دیتابیس
- dump/import کامل SQL برای sync روزمره ممنوع.
- API نسخه‌دار با احراز هویت قوی و حداقل دسترسی.
- شناسه پایدار رکورد، idempotency key و نسخه تغییر.
- حذف با tombstone؛ migration ساختار دیتابیس مستقل و نسخه‌بندی‌شده.
- conflict رکوردی بدون تصمیم کاربر overwrite نشود.

## وضعیت فعلی و محدودیت
مدیریت پروفایل، اعتبارسنجی، credential امن، policy مسیر، اسکن محلی/ریموت، SFTP با host-key pinning، FTPS با TLS، مقایسه سه‌طرفه، Transfer Plan، تأیید مخرب، Backup و اجرای کنترل‌شده Push/Pull پیاده‌سازی شده‌اند. مجموعه ۹۸ آزمون Node.js در GitHub Actions روی Node.js 22 موفق است. تست Electron/GUI و safeStorage واقعی روی ویندوز و آزمایش عملی روی هاست staging باقی است. Database Bridge در مراحل ۲۰ تا ۲۶ توسعه داده می‌شود؛ baseline پس از انتقال خودکار تغییر نمی‌کند.

## اتصال FTPS (مرحله ۷)
- ماژول `ftps-connection.js` از `basic-ftp` برای FTPS صریح (AUTH TLS) استفاده می‌کند.
- TLS با `rejectUnauthorized: true`، نام میزبان SNI و حداقل TLS 1.2 برقرار می‌شود؛ خطای گواهی اتصال را متوقف می‌کند.
- رمز از safeStorage فقط در Main خوانده می‌شود؛ Renderer فقط نتیجه و تعداد ورودی‌های مسیر مقصد را می‌بیند.
- تست اتصال فقط login و فهرست‌کردن مسیر ریشه مقصد را انجام می‌دهد؛ هیچ فایل یا پوشه‌ای تغییر نمی‌کند.
- پورت پیش‌فرض FTPS صریح 21 است؛ implicit FTPS (معمولاً پورت 990) فعلاً پشتیبانی نمی‌شود.
- پروفایل‌های جدید با transport برابر ftp رد می‌شوند؛ پروفایل قدیمی FTP قابل اتصال نیست و باید به SFTP یا FTPS تغییر یابد.


## اسکن ریموت و manifest مقصد (مرحله ۸)
- `remote-scanner.js` manifest مقصد را با مسیرهای نسبی و ساختار مشابه manifest محلی تولید می‌کند.
- SFTP فقط پس از تطبیق host-key ثبت‌شده و FTPS فقط با TLS معتبر اسکن می‌شوند.
- پوشه‌های exclude قبل از پیمایش فرزندان کنار گذاشته می‌شوند؛ symlinkها دنبال نمی‌شوند؛ protectedها فقط metadata می‌گیرند.
- فایل‌های managed به‌صورت stream خوانده و SHA-256 می‌شوند؛ کل محتوای فایل در حافظه جمع نمی‌شود.
- manifest مقصد با پسوند `.remote.json` در userData ذخیره می‌شود؛ شکست اسکن، manifest قبلی را حفظ می‌کند.
- عملیات اسکن فقط‌خواندنی است و هیچ انتقال، حذف یا overwrite ندارد.


## مقایسه سه‌طرفه و baseline مشترک (مرحله ۹)
- ماژول `three-way-compare.js` سه manifest نسخه ۱ را بر اساس مسیر نسبی و fingerprint محتوا مقایسه می‌کند.
- baseline فقط با اقدام صریح کاربر ساخته می‌شود؛ فایل‌های managed باید در دو سمت موجود و hash یکسان داشته باشند.
- فایل‌های protected در baseline علامت‌گذاری می‌شوند، اما تفاوت محتوا/metadata آن‌ها مانع baseline نیست و در مقایسه همیشه نیازمند بررسی دستی هستند.
- وضعیت‌ها: unchanged، localOnly، remoteOnly، sameChange، conflict و protected.
- baseline و manifestها در userData خارج از Repository ذخیره می‌شوند.
- fingerprint محدوده پروفایل مانع استفاده از اسکن‌های قدیمی پس از تغییر مسیر یا مقصد اتصال می‌شود.
- موتور مقایسه فقط گزارش می‌سازد؛ هیچ انتقال، حذف یا overwrite اجرا نمی‌کند.


## طبقه‌بندی تغییرات فایل (مرحله ۱۰)
- موتور مقایسه اکنون تغییرات را در سطح عملیات دسته‌بندی می‌کند: افزودن، ویرایش، حذف و تغییر نام.
- حذف در یک سمت در برابر ویرایش سمت دیگر به‌عنوان تعارض مستقل ثبت می‌شود.
- rename فقط با تطبیق hash یکتا میان مسیر حذف‌شده و مسیر افزوده‌شده در همان سمت تشخیص داده می‌شود؛ تطبیق مبهم به rename تبدیل نمی‌شود.
- تغییر نام هم‌مسیر در دو سمت، renameBothSame و تغییر نام به مقصدهای متفاوت، renameConflict است.
- manifest فاقد hash معتبر برای محتوای managed در وضعیت uncomparable قرار می‌گیرد؛ هیچ تصمیمی از روی hash خالی گرفته نمی‌شود.
- نبود baseline به‌صورت baseline-missing گزارش می‌شود؛ استنتاج حذف/ویرایش از مقایسه دوطرفه انجام نمی‌شود.
- همه خروجی‌ها صرفاً گزارشی هستند و هیچ عملیات فایل اجرا نمی‌شود.


## رابط مرور تغییرات (مرحله ۱۱)
- نتایج مقایسه سه‌طرفه در یک فهرست قابل فیلتر نمایش داده می‌شوند.
- فیلترها شامل همه، تعارض، افزودن، ویرایش، حذف، rename، protected و uncomparable هستند.
- جست‌وجو روی مسیر قدیمی/جدید، نوع تغییر و وضعیت انجام می‌شود.
- هر ردیف جزئیات baseline، لوکال و هاست را در سه ستون بازشونده نمایش می‌دهد؛ وجود/عدم وجود، disposition، حجم، زمان تغییر و SHA-256 قابل مشاهده است.
- برای جلوگیری از فشار UI، حداکثر ۵۰۰ نتیجه پس از فیلتر/جست‌وجو در DOM رندر می‌شود و تعداد کل نتایج اعلام می‌شود.
- این رابط فقط‌خواندنی است و دکمه اجرای انتقال یا حذف ندارد.


## Transfer Plan و dry-run (مرحله ۱۲)
- Main پس از اعتبارسنجی scope و خواندن manifestهای فعلی، compare سه‌طرفه را دوباره اجرا می‌کند و نتیجه را به سازنده pure در `src/transfer-plan.js` می‌دهد.
- طرح شامل عملیات پیشنهادی upload/download، delete و rename در جهت Push/Pull است؛ هر عملیات مسیرهای نسبی، hash منبع، hash مورد انتظار مقصد، اندازه، شناسه پایدار و پرچم destructive دارد.
- عملیات حذف و rename و overwrite مقصد به‌عنوان مخرب علامت‌گذاری شده و نیازمند تأیید مجزای مراحل بعد هستند.
- تعارض، protected، uncomparable، تغییرات یکسان و موارد بدون hash معتبر وارد فهرست اجرا نمی‌شوند و علت ردشان گزارش می‌شود.
- IPC فقط طرح را برمی‌گرداند؛ هیچ adapter انتقال یا متد نوشتن فایل فراخوانی نمی‌شود.
- خروجی صریحاً `mode: dry-run` و `executionEnabled: false` دارد.
- با هر اسکن مجدد یا compare تازه، preview قبلی در Renderer پاک می‌شود تا طرح قدیمی به‌عنوان وضعیت فعلی نمایش داده نشود.


## پیش‌نمایش و تأیید مجزای عملیات مخرب (مرحله ۱۳)
- هر ردیف Transfer Plan جزئیات مسیر، جهت Push/Pull، اندازه، شناسه عملیات، hash منبع و hash مورد انتظار مقصد را نشان می‌دهد.
- هر عملیات destructive یک انتخاب مستقل دارد؛ کاربر فقط مواردی را که می‌خواهد برای مراحل بعد تأیید کند علامت می‌زند.
- Main پیش از نمایش پنجره تأیید سیستم، plan را از manifestهای فعلی دوباره می‌سازد و fingerprint و شناسه تک‌تک عملیات انتخابی را بررسی می‌کند.
- تأیید نهایی با پنجره native هشدار Electron و گزینه پیش‌فرض انصراف انجام می‌شود.
- رسید تأیید فقط در حافظه Main نگهداری می‌شود، به پروفایل، fingerprint طرح و شناسه عملیات متصل است و پس از ۱۰ دقیقه منقضی می‌شود.
- اسکن مجدد، ثبت baseline، تغییر پروفایل/کلید میزبان یا ساخت dry-run جدید، تأیید قبلی را باطل می‌کند.
- این مرحله هیچ عملیات فایل را اجرا نمی‌کند؛ `executionEnabled: false` باقی می‌ماند. رسید صرفاً برای اتصال امن مراحل بعدی آماده شده است.


## تهیه نسخه پشتیبان پیش از تغییر (مرحله ۱۴)
- Backup فقط برای عملیات مخرب تأییدشده در مرحله ۱۳ ساخته می‌شود؛ Main طرح جاری و انقضای رسید تأیید را دوباره بررسی می‌کند.
- برای هر عملیات، مقصد واقعیِ در معرض تغییر مشخص می‌شود: overwrite از مسیر مقصد، delete از مسیر حذف‌شونده و rename از مسیر قدیمی.
- اندازه مقصد از اندازه منبع انتقال جدا نگهداری می‌شود تا صحت Backup با اندازه فایل درست سنجیده شود.
- نسخه فایل‌های محلی و ریموت در مخزن محلی برنامه زیر `userData/site-sync-data/backups/` ذخیره می‌شوند؛ هیچ فایل Backup روی هاست نوشته نمی‌شود.
- SFTP با host-key pinning و FTPS با TLS معتبر فقط stream خواندن فایل مقصد را فراهم می‌کنند.
- فایل موقت Backup با مجوز محدود نوشته می‌شود؛ SHA-256 و اندازه محتوا هنگام دریافت و سپس با خواندن مجدد فایل ذخیره‌شده بررسی می‌شود.
- manifest نشست Backup به‌صورت اتمیک و پس از هر فایل به‌روزرسانی می‌شود. در شکست، نشست `failed` می‌ماند و فایل اصلی/ریموت تغییر نمی‌کند.
- پس از اتمام، Main دوباره fingerprint طرح و اعتبار رسید را بررسی می‌کند. Backup قدیمی یا تأیید منقضی برای مرحله بعد معتبر نمی‌شود.
- این مرحله فقط نسخه پشتیبان ایجاد می‌کند؛ Push/Pull/delete/rename واقعی همچنان غیرفعال است.


## اجرای Push کنترل‌شده (مرحله ۱۵)
- ماژول src/push-executor.js عملیات Push را در بسته‌های حداکثر ۲۵تایی اجرا می‌کند؛ شکست یک عملیات، ادامه همان بسته و بسته‌های بعدی را متوقف می‌کند.
- Main پیش از اجرا طرح را از manifestهای فعلی بازسازی و fingerprint را تطبیق می‌دهد؛ سپس تأیید native جداگانه اجرای Push را می‌گیرد.
- عملیات مخرب Push فقط با رسید تأیید منطبق و نشست Backup کامل و مجدداً hash-verified مجاز است.
- فایل منبع محلی برای upload و rename قبل از استفاده دوباره SHA-256 و metadata می‌شود؛ symlink و مسیر خارج از ریشه رد می‌شوند.
- SFTP با host-key pinning و FTPS با TLS معتبر adapter نوشتن ارائه می‌کنند؛ اجزای مسیر مقصد و والدها از نظر symlink و نوع فایل/پوشه بررسی می‌شوند.
- مقصد پیش از overwrite/delete/rename دوباره hash می‌شود؛ upload ابتدا به فایل موقت ریموت انجام و سپس جایگزین می‌شود.
- پس از upload/rename، hash و اندازه مقصد دوباره بررسی می‌شود؛ حذف نیز با بررسی نبودن فایل در مقصد تأیید می‌شود.
- اجرای هم‌زمان Push برای هر پروفایل قفل می‌شود و اسکن/ویرایش همان پروفایل تا پایان Push مسدود است.
- حداکثر یک retry فقط برای خطاهای شبکه transient انجام می‌شود؛ خطا یا عدم تطابق باعث توقف بسته و درخواست اسکن مجدد می‌شود.
- اجرای موفق/ناقص، baseline را خودکار جابه‌جا نمی‌کند؛ کاربر باید هر دو سمت را دوباره اسکن و مقایسه کند.
- مجموعه آزمون Node.js در GitHub Actions روی Node.js 22 اجرا شد: ۹۸ موفق و صفر ناموفق؛ GUI ویندوز و هاست staging واقعی باقی است.


## اجرای Pull (مرحله ۱۶)
- pull-executor.js فقط download، delete-local و rename-local را می‌پذیرد؛ مسیرها از plan بازسازی‌شده در Main می‌آیند.
- فایل ریموت پیش از دریافت با SHA-256 و اندازه بررسی می‌شود؛ دریافت stream به فایل موقت همان پوشه می‌رود، سپس hash و مقصد محلی دوباره بررسی و فایل با rename جایگزین می‌شود.
- مجوز فایل موجود حفظ می‌شود؛ فایل جدید با مجوز محدود ایجاد می‌شود؛ فایل موقت ناقص در شکست پاک و از اسکن‌های بعدی exclude می‌شود.
- حذف محلی فقط پس از تأیید نبودن فایل ریموت و تطبیق hash محلی اجرا می‌شود؛ rename محلی نیز hash مبدأ/مقصد را بررسی می‌کند.
- عملیات مخرب Pull نیازمند تأیید native، رسید همان fingerprint و Backup کامل از مقصد محلی است.
- SFTP با host-key pinning و FTPS با TLS معتبر فقط API خواندن را در اختیار Pull قرار می‌دهند.
- Pull و Push برای هر پروفایل قفل مشترک دارند؛ انتقال ترتیبی در بسته‌های حداکثر ۲۵تایی و با حداکثر یک retry transient انجام می‌شود.
- مجموعه آزمون Node.js در GitHub Actions: ۹۸ موفق، صفر ناموفق؛ GUI ویندوز و هاست staging واقعی باقی است.


## تاریخچه عملیات (مرحله ۱۸)
- رویدادهای موفق/ناموفق در userData/site-sync-data/history/ و به‌صورت جدا برای هر پروفایل نگهداری می‌شوند.
- Main تنها نویسنده است؛ Renderer از IPC فقط ۱۰۰ مورد آخر را می‌خواند.
- حداکثر ۵۰۰ رکورد، نوشتن اتمیک و توقف امن در صورت JSON خراب.
- secret، token، endpoint، مسیر فایل و محتوای فایل وارد گزارش نمی‌شوند.


## بازیابی و Rollback (مرحله ۱۹)
- فهرست نشست‌های Backup از پوشه محلی هر پروفایل خوانده می‌شود؛ Renderer فقط شناسه نشست را می‌فرستد.
- بازیابی فقط برای نشست‌های جدید با متادیتای post-state و عملیات upload/download/delete فعال است؛ rename و نشست‌های قدیمی رد می‌شوند.
- قبل از بازیابی، SHA-256 فایل Backup و وضعیت/هش مقصد فعلی کنترل می‌شود؛ مقصد تغییرکرده overwrite نمی‌شود.
- فایل محلی با فایل موقت و rename اتمیک و فایل ریموت با upload امن SFTP/FTPS بازیابی می‌شود.
- در خطا ادامه متوقف می‌شود و نتیجه جزئی برمی‌گردد؛ عملیات موفق قبلی خودکار معکوس نمی‌شوند.


## قرارداد API داده (مرحله ۲۰)
- قرارداد نسخه‌دار در `contracts/site-sync-v1.openapi.json` و سند `docs/STAGE-20-API-CONTRACT.md` نگهداری می‌شود.
- API مستقل از CMS و ساختار فیزیکی دیتابیس است؛ با collectionهای منطقی و schema allowlist کار می‌کند.
- discovery با capabilities و collections، خواندن با cursor پایدار، preview بدون نوشتن و apply اتمیک تعریف شده‌اند.
- شناسه رکورد و revision رشته‌های opaque هستند؛ revision سمت سرور تولید و برای optimistic concurrency استفاده می‌شود.
- عملیات apply دارای Idempotency-Key است؛ ذخیره durable inbox/outbox در مرحله ۲۲ پیاده می‌شود.
- قرارداد به معنی وجود endpoint نیست؛ پیاده‌سازی سمت سایت هنوز فعال نشده است.


## احراز هویت API و کلیدهای سایت (مرحله ۲۱)
- کلیدهای API مستقل از credentialهای SFTP/FTPS و در api-keys.enc.json ذخیره می‌شوند.
- src/api-key-manager.js قالب کلید site-issued را اعتبارسنجی، با safeStorage رمزگذاری و هنگام خواندن fingerprint را بررسی می‌کند.
- Renderer فقط وضعیت وجود کلید را می‌بیند؛ secret به رابط بازگردانده نمی‌شود.
- کلید از پنل مدیریتی سایت صادر می‌شود؛ برنامه امکان تولید کلید سمت سرور ندارد.
- حذف محلی کلید، revoke سمت سرور نیست. پروتکل rotation دو مرحله‌ای در OpenAPI و سند مرحله ۲۱ تعریف شده است.
- endpointهای احراز هویت هنوز سمت سایت پیاده‌سازی نشده‌اند.


## Outbox/Inbox داده (مرحله ۲۲)
- `data-sync-store.js` صف outbox/inbox مستقل برای هر پروفایل نگه می‌دارد؛ payloadها با safeStorage رمزگذاری می‌شوند و فایل‌های queue در userData خارج از Repository هستند.
- Outbox با batchId و Idempotency-Key پایدار کار می‌کند؛ payload تغییرکرده با batchId تکراری رد می‌شود. lease و recovery بعد از restart، همان کلید را حفظ می‌کنند.
- نتیجه apply فقط با پاسخ اتمیک و batchId منطبق ثبت می‌شود؛ conflict و failure terminal و transient retry با backoff محدود است.
- Inbox صفحه‌ها را با snapshotRevision/cursor deduplicate می‌کند و cursor بعدی فقط پس از acknowledge اعمال محلی صفحه جاری جلو می‌رود.
- IPC فقط summary غیرمحرمانه صف را نمایش می‌دهد؛ عملیات enqueue/claim/apply هنوز به UI یا شبکه متصل نشده‌اند.
- حذف پروفایل، صف محلی همان پروفایل را پاک می‌کند؛ داده‌های pending در ظرفیت پر حذف نمی‌شوند. metadata فشرده idempotency و صفحه‌های acknowledged برای جلوگیری از deduplication regression نگهداری می‌شود.


## همگام‌سازی انتخابی داده‌ها (مرحله ۲۳)
- `src/site-api-client.js` یک HTTP client فقط‌خواندنی برای API داده نسخه ۱ است؛ مقصد فقط HTTPS origin ثبت‌شده پروفایل و مسیر ثابت `/api/site-sync/v1` است.
- Bearer token فقط در header ارسال می‌شود؛ URLها و خطاها حاوی token نیستند. redirect، origin متفاوت، پاسخ غیر JSON، JSON نامعتبر، پاسخ بزرگ‌تر از ۵ MiB و timeout رد می‌شوند.
- `src/data-sync-selection.js` فقط collectionهای allowlistشده با قابلیت pull را برای انتخاب کاربر می‌پذیرد؛ push-only در UI غیرفعال است.
- انتخاب collectionها برای هر پروفایل جدا در `userData/site-sync-data/data-sync-settings/` ذخیره می‌شود.
- دریافت صفحه با cursor و snapshot سرور انجام می‌شود؛ صفحه ابتدا با safeStorage در Inbox ذخیره می‌شود، سپس فقط خلاصه و حداکثر ۲۰ رکورد برای preview به Renderer می‌رود.
- فیلدهای برگشتی هر رکورد باید عضو `readableFields` همان collection باشند؛ داده خارج از allowlist رد می‌شود.
- در این مرحله هیچ local DB write، apply API، outbox send یا حذف رکورد انجام نمی‌شود. صفحه pending تا زمان اعمال محلی و acknowledge مراحل بعدی باقی می‌ماند؛ cursor جلو نمی‌رود.
- اگر endpointهای API روی سایت نصب نباشند، UI خطای endpoint unavailable را نشان می‌دهد و موفقیت ساختگی گزارش نمی‌کند.


## تعارض داده و tombstone (مرحله ۲۴)
- `src/data-conflict.js` یک موتور pure و فقط‌خواندنی برای مقایسه سه snapshot رکوردی `base/local/remote` اضافه می‌کند.
- محتوای JSON با کلیدهای مرتب fingerprint می‌شود؛ revisionهای سرور opaque هستند و هرگز به‌عنوان عدد یا ترتیب زمانی مقایسه نمی‌شوند.
- وضعیت‌ها شامل unchanged، local-only-change، remote-only-change، same-change، same-create، conflict و incomplete هستند.
- ویرایش همزمان متفاوت، create همزمان متفاوت، delete-vs-modify و tombstone بدون baseline به‌عنوان conflict مشخص می‌شوند.
- نبود رکورد به‌تنهایی حذف نیست؛ فقط state=deleted با revision و deletedAt معتبر tombstone محسوب می‌شود.
- tombstone دارای data خالی و تاریخ حذف ISO-8601 است؛ در API و Inbox رمزگذاری‌شده حفظ می‌شود.
- preview تعداد tombstoneها و زمان حذف را نمایش می‌دهد؛ هیچ physical delete یا auto-purge وجود ندارد.
- موتور conflict فعلاً pure/tested است؛ خواندن local snapshot و اتصال به migration/database در مراحل ۲۵ و ۲۶ انجام می‌شود.


## دیتابیس وضعیت همگام‌سازی و migrationها (مرحله ۲۵)
- فایل src/data-database.js یک SQLite محلی مستقل در userData/site-sync-data/data-state.sqlite مدیریت می‌کند؛ این فایل دیتابیس سایت یا WordPress نیست و هیچ اتصال MySQL/SQL به هاست ندارد.
- جدول schema_migrations نسخه، نام، checksum تابع migration و زمان اجرا را ثبت می‌کند. نسخه‌های ناشناخته، checksum دستکاری‌شده، ترتیب گسسته و دیتابیس جدیدتر fail closed می‌شوند.
- migrationها به ترتیب و در تراکنش BEGIN IMMEDIATE اجرا می‌شوند؛ خطا باعث ROLLBACK می‌شود.
- پیش از هر ارتقای دیتابیس موجود، اتصال بسته و نسخه فعلی به‌صورت فایل SQLite جدا در database-backups/ کپی می‌شود. فایل Backup با نام یکتا و مجوز محدود نگهداری می‌شود؛ پاک‌سازی خودکار ندارد. ساخت دیتابیس تازه Backup بی‌دلیل تولید نمی‌کند.
- migration نسخه ۱ جدول‌های record_baselines، data_cursors و data_conflicts را ایجاد می‌کند.
- migration نسخه ۲ جدول مستقل record_tombstones و indexهای جست‌وجو را اضافه می‌کند؛ foreign key حذف منطقی و baseline را مرتبط می‌کند.
- profile_key در جدول‌ها hash شناسه پروفایل است؛ شناسه خام پروفایل ذخیره نمی‌شود.
- payload رکوردهای فعال با Electron safeStorage رمزگذاری می‌شود؛ فقط ciphertext در SQLite می‌ماند. نبود safeStorage باعث رد نوشتن است، نه ذخیره plaintext.
- fingerprint محتوای canonical JSON هنگام خواندن دوباره کنترل می‌شود؛ ciphertext خراب یا payload دستکاری‌شده fail closed است.
- storeBaselinePage هر صفحه را در یک تراکنش ثبت می‌کند؛ رکوردهای حذف‌شده با data خالی، revision و deletedAt معتبر به جدول tombstone می‌روند.
- Main در startup migration را قبل از فعال‌سازی IPC اجرا می‌کند و حذف پروفایل، state همان پروفایل را از دیتابیس محلی پاک می‌کند.
- مرحله ۲۵ فقط زیرساخت و schema محلی را می‌سازد. هنوز صفحه Inbox به دیتابیس اعمال نمی‌شود، cursor جلو نمی‌رود، API apply اجرا نمی‌شود و دیتابیس واقعی سایت تغییر نمی‌کند؛ اتصال و preview در مرحله ۲۶ است.


## مدیریت دیتابیس و پیش‌نمایش تغییرات داده (مرحله ۲۶)
- Renderer بخش وضعیت SQLite محلی را به تفکیک پروفایل نشان می‌دهد: schema version، تعداد baselineها، tombstoneها، conflictهای ثبت‌شده، cursorهای SQLite و وضعیت صف Inbox/Outbox.
- Main فقط با شناسه پروفایل و collection انتخاب‌شده کار می‌کند؛ Renderer هیچ مسیر فایل یا query دلخواهی به SQLite نمی‌دهد.
- data-db:preview-page فقط صفحه pending رمزگذاری‌شده Inbox را می‌خواند و baseline همان شناسه‌های رکورد را از SQLite بازیابی می‌کند.
- src/data-preview.js snapshot ریموت را با baseline مقایسه می‌کند؛ baseline به‌عنوان وضعیت قبلی و local comparison side فقط برای نمایش delta سمت سرور استفاده می‌شود. این مقایسه ادعای وجود یا خواندن دیتابیس واقعی محلی نیست.
- وضعیت‌های remote-only-change، remote-only-create، unchanged و conflict با revision opaque و tombstone منطقی نمایش داده می‌شوند.
- برای جلوگیری از false delete، فقط شناسه‌های موجود در صفحه دریافت‌شده مقایسه می‌شوند؛ نبود یک رکورد در یک صفحه pagination هرگز به‌عنوان حذف تعبیر نمی‌شود.
- پیش‌نمایش حداکثر ۲۰۰ رکورد هر صفحه است؛ محتوای نمایشی هر رکورد تا ۱۲۰۰ کاراکتر محدود می‌شود.
- همه عملیات preview فقط خواندنی‌اند: هیچ write در SQLite، هیچ اعمال Inbox، هیچ API apply، هیچ physical delete و هیچ cursor advance انجام نمی‌شود.
- جدول conflict در SQLite صرفاً شمارش وضعیت ثبت‌شده را نشان می‌دهد؛ این مرحله conflictها را persist یا resolve نمی‌کند.
- دریافت صفحه، preview را کهنه می‌کند و کاربر باید preview جدید بسازد؛ هیچ دکمه Apply در UI وجود ندارد.


## آزمون‌های یکپارچه و بازیابی (مرحله ۲۷)
- test/integration-recovery.test.js زنجیره واقعی ماژول‌های DataSyncStore، SQLite DataDatabase، DataPreview، DataConflict، BackupManager و RollbackManager را روی فایل‌سیستم موقت اجرا می‌کند.
- Inbox رمزگذاری‌شده پس از ساخت مجدد store بازیابی می‌شود؛ خطای شبیه‌سازی‌شده در مرحله اعمال محلی نباید pending را پاک کند یا cursor را جلو ببرد.
- پس از اعمال موفق شبیه‌سازی‌شده، baseline/tombstone ثبت و سپس Inbox acknowledge می‌شود؛ acknowledge تکراری idempotent است.
- شبیه‌ساز شبکه، قطع ارتباط پس از dispatch درخواست را ایجاد می‌کند؛ Outbox باید retry را با همان Idempotency-Key انجام دهد.
- دو claim هم‌زمان برای یک batch فقط یک برنده دارند.
- conflict و delete-vs-modify با revisionهای opaque به‌صورت conflict باقی می‌مانند.
- Backup فایل محلی با hash تأیید می‌شود و rollback فقط وقتی target با وضعیت مورد انتظار مطابقت دارد انجام می‌شود؛ تغییر دستی بعدی کاربر مانع overwrite است.
- تست‌ها از فایل‌های موقت و adapter رمزنگاری آزمایشی استفاده می‌کنند؛ هیچ سایت، هاست staging یا دیتابیس production لمس نمی‌شود.


## سخت‌سازی امنیت (مرحله ۲۸)
- `security-utils.js` لایه مشترک redaction برای متن، object و خطا فراهم می‌کند.
- `operation-history.js` پیش از ذخیره، summary و message را پاک‌سازی می‌کند؛ ساختار ذخیره‌سازی محلی و محدودیت ۵۰۰ رویداد حفظ شده است.
- هیچ secret به Renderer منتقل نمی‌شود و CSP موجود self-only باقی می‌ماند.

## بسته‌بندی و چرخه انتشار (مرحله ۲۹)
- Electron Builder پیکربندی NSIS و portable برای Windows x64 دارد.
- خروجی در `release/` قرار می‌گیرد؛ پوشه از Git مستثنا است.
- workflow ویندوز تست Node.js را قبل از build اجرا می‌کند و artifact unsigned یا Draft Release می‌سازد.
- GitHub Releases کانال توزیع نسخه‌هاست؛ runtime updater تا تکمیل امضای کد و آزمون upgrade/rollback فعال نیست.


## وضعیت پذیرش و انتشار
مرحله ۳۰ چک‌لیست پذیرش Windows/staging را تثبیت می‌کند. workflow بسته‌بندی تعریف شده، اما artifact تنها پس از اجرای موفق workflow قابل ادعاست. توسعه تمام شده تلقی می‌شود؛ انتشار عمومی منوط به پذیرش میدانی است.
