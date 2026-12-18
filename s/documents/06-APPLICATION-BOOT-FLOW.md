# مرحله ۲ از ۲۰ — جریان اجرای برنامه، ورود، نشست و مسیریابی صفحات

> این سند جریان واقعی فایل‌های ورودی را از روی کد شاخه main توضیح می‌دهد. مبنا: commit مرجع 130bff777ec3e85c79222fd48097829107c581af به‌علاوه فایل‌های خوانده‌شده در مرحله دوم. اگر کد تغییر کرد، این توضیح باید دوباره با نسخه جدید تطبیق داده شود.

## ۱. تصویر کلی چرخه درخواست

درخواست معمول پنل از این مسیر عبور می‌کند:

1. مرورگر یک URL مانند index.php?module=dashboard را درخواست می‌کند.
2. index.php فایل‌های bootstrap، helper، security و auth را بارگذاری می‌کند.
3. bootstrap timezone و session را آماده می‌کند، کلاس‌های مشترک را بارگذاری و اتصال PDO را از config/database.php می‌سازد.
4. index.php وجود PDO را بررسی می‌کند؛ اگر اتصال برقرار نباشد کاربر به login.php هدایت می‌شود.
5. auth_ensure_schema($pdo) جداول پایه users و business_profiles را در صورت نبودن ایجاد می‌کند.
6. auth_current_user($pdo) شناسه ذخیره‌شده در session را به رکورد فعال users تبدیل می‌کند.
7. نقش کاربر و module درخواستی بررسی می‌شود.
8. config/modules.php برای یافتن عنوان و فایل entry ماژول خوانده می‌شود.
9. app/views/header.php رندر می‌شود، سپس فایل entry ماژول با require اجرا می‌شود و در پایان app/views/footer.php خروجی مشترک را کامل می‌کند.

نکته: همه فایل‌های مستقل ریشه الزاماً از index.php عبور نمی‌کنند. login.php، register.php، logout.php، profile_update.php و endpointهای مستقیم ماژول‌ها مسیر اجرای مستقل دارند؛ بنابراین نباید فرض کرد کنترل دسترسی index.php به‌طور خودکار آن‌ها را محافظت می‌کند.

## ۲. Bootstrap و اتصال دیتابیس

فایل مرجع: app/bootstrap.php

ترتیب واقعی:
- timezone PHP روی Asia/Tehran تنظیم می‌شود.
- در درخواست غیر CLI، اگر session فعال نباشد session_start اجرا می‌شود.
- APP_ROOT و APP_ENV تعریف می‌شوند؛ مقدار فعلی APP_ENV برابر development است.
- کلاس‌های JsonStorage، Database، security، KnowledgeProcessingStore و JobQueue بارگذاری می‌شوند.
- config/database.php خوانده و Database::connect اجرا می‌شود.
- اتصال PDO با exception mode، fetch پیش‌فرض associative و emulate prepares خاموش ساخته می‌شود.
- سپس timezone نشست دیتابیس با offset ثابت +03:30 تنظیم می‌شود.
- خطای اتصال یا تنظیم timezone در error_log ثبت می‌شود. در شکست اتصال، متغیر $pdo برابر null می‌شود تا صفحات بتوانند خطا را مدیریت کنند.

پیامدهای توسعه:
- تغییر bootstrap می‌تواند روی تقریباً تمام صفحات و endpointهایی که آن را include می‌کنند اثر بگذارد.
- فایل config/database.php را از نظر نام کلیدها و ساختار config بخوان؛ هیچ رمز دیتابیس یا secret را در اسناد/لاگ وارد نکن.
- timezone برنامه عمداً ایران است؛ تغییر آن تصمیم زیرساختی است و نباید برای رفع یک مشکل موضعی انجام شود.
- APP_ENV فعلی development است؛ رفتارهای وابسته به محیط را پیش از تغییر بررسی کن.

## ۳. احراز هویت و ساخت schema پایه

فایل مرجع: app/auth.php

تابع auth_ensure_schema:
- جدول users را در صورت نبودن ایجاد می‌کند؛ فیلدهای اصلی شامل id، name، email، password_hash، role، status و timestampهاست.
- جدول business_profiles را در صورت نبودن ایجاد می‌کند؛ کلید اصلی آن user_id است و FK آن به users با ON DELETE CASCADE تعریف شده است.
- این دو جدول، schema پایه‌ای هستند که در زمان اجرا بررسی/ایجاد می‌شوند؛ این کار به معنی وجود schema کامل همه ماژول‌ها نیست.

تابع auth_current_user:
- مقدار session با کلید auth_user_id را به عدد صحیح معتبر تبدیل می‌کند.
- کاربر را از جدول users می‌خواند.
- اگر کاربر وجود نداشته یا status او active نباشد، کلید auth_user_id از session حذف و null برگردانده می‌شود.
- در حالت موفق، اطلاعات id، name، email، role و status را برمی‌گرداند.

تابع auth_login:
- کاربر را بر اساس ایمیل lowercase/trim شده پیدا می‌کند.
- تنها status برابر active و password_verify موفق اجازه ورود می‌دهد.
- بعد از ورود موفق session_regenerate_id(true) اجرا و auth_user_id ذخیره می‌شود.

تابع auth_logout:
- auth_user_id را از session حذف می‌کند و در صورت فعال بودن session شناسه نشست را regenerate می‌کند.

تابع auth_redirect_for_user:
- admin را به dashboard و بقیه نقش‌ها را به wordpress-publishing هدایت می‌کند.

## ۴. جریان ثبت‌نام

فایل: register.php

- bootstrap، helpers، security و auth بارگذاری می‌شوند.
- در صورت نبود PDO پیام خطای اتصال نمایش داده می‌شود.
- schema پایه بررسی/ایجاد و وضعیت session فعلی کنترل می‌شود؛ کاربر واردشده به مقصد نقش خود هدایت می‌شود.
- فرم POST شامل csrf_token، company_name، email، password و password_confirm است.
- CSRF، نام شرکت، ایمیل، حداقل ۱۰ کاراکتر رمز و تطابق تکرار رمز بررسی می‌شود.
- رکورد users با role='user' و status='pending' ایجاد می‌شود.
- سپس business_profiles برای همان user_id ایجاد می‌شود.
- پس از موفقیت، مرورگر به login.php?registered=1 هدایت می‌شود.
- ایمیل تکراری با خطای integrity/duplicate مدیریت می‌شود.

نتیجه مهم: ثبت‌نام به‌تنهایی دسترسی پنل نمی‌دهد. حساب pending تا زمان فعال‌سازی/تأیید مدیر نمی‌تواند وارد شود. منطق دقیق تأیید مدیر را باید در ماژول user-management و endpointهای مرتبط بررسی کرد؛ این سند فقط جریان ثبت‌نام را پوشش می‌دهد.

## ۵. جریان ورود و خروج

login.php:
- همان bootstrap و توابع مشترک را بارگذاری می‌کند.
- schema پایه را بررسی می‌کند.
- اگر کاربر فعال از قبل وارد شده باشد، او را بر اساس نقش redirect می‌کند.
- POST با CSRF و اعتبارسنجی اولیه ایمیل/رمز بررسی می‌شود.
- auth_login مسئول بررسی password_hash و status است.
- اگر ورود ناموفق باشد، status حساب دوباره خوانده می‌شود تا پیام pending از رمز اشتباه تفکیک شود.
- پیام‌ها به کاربر نمایش داده می‌شوند؛ خطای فنی در error_log ثبت می‌شود.

logout.php:
- bootstrap و auth را بارگذاری می‌کند.
- auth_logout را اجرا و سپس به login.php redirect می‌کند.
- این endpoint در کد فعلی با درخواست GET فراخوانی می‌شود؛ قبل از تغییر روش خروج، تمام لینک‌ها و سازگاری را بررسی کن.

## ۶. جریان درخواست پنل در index.php

- بعد از includeهای اولیه، اگر PDO معتبر نباشد redirect به login.php انجام می‌شود.
- auth_ensure_schema و auth_current_user اجرا می‌شوند؛ نبود کاربر معتبر نیز redirect به login.php دارد.
- config/modules.php به‌عنوان آرایه mapping خوانده می‌شود.
- module از GET خوانده می‌شود؛ مقدار پیش‌فرض dashboard است.
- نقش admin اجازه ورود به صفحات مدیریتی را دارد، اما اگر یکی از ماژول‌های customerModules را بخواهد، به dashboard هدایت می‌شود؛ استثناهای seo-analysis-history و seo-check در شرط فعلی وجود دارند.
- نقش غیر admin فقط اجازه moduleهای فهرست customerModules را دارد؛ بقیه درخواست‌ها به wordpress-publishing هدایت می‌شوند.
- اگر کلید module در config/modules.php نباشد، HTTP 404 تنظیم و module به not_found تغییر می‌کند.
- عنوان صفحه و entry از آرایه config گرفته می‌شود.
- header، entry و footer به ترتیب require می‌شوند.

فهرست customerModules در index.php:
- wordpress-publishing
- instagram-connect
- jobs
- seo-check
- seo-analysis-history

نکته ظریف: فهرست دسترسی در index.php و منطق نمایش لینک‌ها در header.php دو منطق جدا هستند. پنهان بودن لینک در UI به‌تنهایی کنترل دسترسی نیست؛ هر endpoint مستقیم نیز باید مجوز خودش را بررسی کند.

## ۷. نقش‌ها و منوی ناوبری

فایل: app/views/header.php

- نقش admin منوی مدیریتی را می‌بیند و کاربر عادی منوی مشتری را.
- مسیرهای user-management، content-operations و keyword-bank از نظر active navigation زیر user-management گروه‌بندی می‌شوند.
- seo-analysis-history از آرایه منوی header حذف می‌شود، هرچند در config/modules.php وجود دارد.
- عنوان نمایشی حساب کاربر عادی از business_profiles.company_name گرفته می‌شود؛ در صورت نبودن، users.name استفاده می‌شود.
- برای کاربر عادی header تنظیمات tenant، سایت WordPress و اطلاعات profile_details را می‌خواند و بر اساس تکمیل اطلاعات و تعداد تصاویر، سطح ۰ تا ۳ را محاسبه می‌کند.
- این محاسبه در header فقط نمایش سطح است؛ برای تغییر قواعد سطح‌بندی باید تمام محل‌های مصرف این معیارها بررسی شوند.
- برای admin جدول admin_notifications در صورت نبودن ایجاد و تعداد اعلان‌های خوانده‌نشده محاسبه می‌شود.
- منوی حساب، ویرایش پروفایل، خروج و برای کاربر عادی پنجره پیشنهاد/بازخورد در همین فایل رندر می‌شوند.
- برای صفحات کاربر عادی با moduleهای wordpress-publishing، instagram-connect و jobs، اسکریپت فعال/غیرفعال‌سازی عملیات محتوا به operations_api.php درخواست می‌فرستد و پس از فعال‌سازی keyword-bank_generate.php را صدا می‌زند. این رفتار را هنگام تغییر activation flow حتماً با endpointها تطبیق بده.

## ۸. Footer و ابزارهای مشترک رابط

فایل: app/views/footer.php

- main صفحه بسته می‌شود.
- assets/js/fa-localize.js و assets/js/app.js بارگذاری می‌شوند.
- برای عنوان‌های panel آیکون بر اساس متن عنوان انتخاب می‌شود.
- یک dialog مشترک برای تأیید عملیات ساخته می‌شود و window.appConfirm به‌صورت Promise در دسترس صفحات قرار می‌گیرد.
- فرم دارای data-app-confirm قبل از submit تأیید می‌گیرد؛ پس از تأیید با requestSubmit دوباره ارسال می‌شود.
- window.appAlert و window.alert به toast داخلی تبدیل می‌شوند.
- خطاهای JS و unhandled promise در header نیز به toast نمایش داده می‌شوند.

قبل از تغییر alert/confirm یا submit، مصرف‌کنندگان data-app-confirm، appConfirm و appAlert را در کل مخزن جست‌وجو کن؛ تغییر این API مشترک می‌تواند چندین ماژول را تحت تأثیر قرار دهد.

## ۹. CSRF و مرزهای امنیتی

فایل: app/security.php

- csrf_token یک token تصادفی ۳۲ بایتی hex در session ایجاد و بازمی‌گرداند.
- csrf_is_valid با hash_equals مقدار ارسال‌شده را با token session مقایسه می‌کند.
- این فایل primitive مربوط به CSRF را فراهم می‌کند؛ خودش احراز هویت یا مجوزدهی کامل انجام نمی‌دهد.
- توضیح کامنت ابتدای فایل درباره «پیاده‌سازی آینده احراز هویت» با وجود app/auth.php و جریان فعلی برنامه قدیمی/گمراه‌کننده به نظر می‌رسد؛ قبل از اصلاح آن، کل کاربردهای security را بررسی کن.
- CSRF جایگزین authentication، authorization، validation، rate limiting یا کنترل مالکیت داده نیست.
- برای endpoint مستقیم، به کنترل دسترسی index.php تکیه نکن؛ endpoint باید session و نقش/مالکیت لازم را مستقل بررسی کند.

## ۱۰. به‌روزرسانی پروفایل

فایل: profile_update.php

- پاسخ JSON و no-store تنظیم می‌شود.
- PDO، کاربر واردشده، روش POST و CSRF بررسی می‌شوند.
- نام شرکت و ایمیل اعتبارسنجی می‌شوند و ایمیل تکراری برای کاربر دیگر رد می‌شود.
- اگر رمز جدید وارد شده باشد، رمز فعلی verify، حداقل ۸ کاراکتر و تطابق رمز جدید بررسی می‌شود.
- users.name و email به‌روزرسانی می‌شوند؛ برای کاربر غیر admin مقدار business_profiles.company_name نیز insert/update می‌شود.
- این endpoint شناسه کاربر را از session می‌گیرد؛ نباید user_id ارسالی مرورگر را مبنای مالکیت قرار داد.
- حداقل رمز ثبت‌نام ۱۰ کاراکتر است ولی حداقل رمز جدید در این endpoint ۸ کاراکتر است؛ این تفاوت واقعی کد است و در صورت یکسان‌سازی باید به‌عنوان تصمیم محصول و تغییر سازگاری بررسی شود.

## ۱۱. نکات حیاتی برای توسعه‌دهنده بعدی

1. ابتدا مشخص کن درخواست از index.php می‌گذرد یا endpoint مستقیم است.
2. مسیر مشترک bootstrap را برای session و PDO بررسی کن.
3. برای صفحات پنل، هر سه لایه را جدا ببین: mapping در config/modules.php، مجوز در index.php و کنترل‌های داخل endpoint.
4. role و status دو مفهوم متفاوت‌اند: role سطح دسترسی را تعیین می‌کند؛ status فعال بودن حساب را.
5. ثبت‌نام کاربر عادی را pending می‌سازد؛ فعال‌سازی مدیر را با ثبت‌نام اشتباه نگیر.
6. CSRF فقط صحت token فرم را می‌سنجد؛ مجوز و مالکیت داده باید جداگانه بررسی شوند.
7. header.php منطق محاسبه سطح، اعلان‌ها و activation را هم دارد؛ تغییر آن فقط تغییر ظاهری نیست.
8. footer.php APIهای عمومی appConfirm و appAlert را تعریف می‌کند؛ مصرف‌کنندگان را قبل از تغییر پیدا کن.
9. هیچ تست runtime یا امنیتی با این مطالعه انجام نشده؛ فقط مسیر اجرای کد از روی فایل‌ها trace شده است.
10. مرحله بعدی باید جریان داده و ذخیره‌سازی را از endpointها تا DB/JSON/file system بررسی کند.

## ۱۲. موارد نیازمند بازبینی در مراحل بعد

- فهرست کامل endpointهای مستقیم و ماتریس احراز هویت/نقش/CSRF/ownership آن‌ها.
- جریان کامل تأیید یا رد حساب pending در user-management.
- تطبیق منطق نمایش منو با مجوز واقعی endpointها.
- بررسی تراکنش‌پذیری ثبت‌نام؛ در کد فعلی درج users و business_profiles در یک transaction صریح قرار نگرفته است.
- بررسی session cookie flags و تنظیمات محیط production؛ در فایل‌های مطالعه‌شده این مرحله تأیید نشده است.
- تست واقعی ورود، ثبت‌نام، pending، غیرفعال‌سازی، خروج و به‌روزرسانی پروفایل در محیط آزمایشی.
