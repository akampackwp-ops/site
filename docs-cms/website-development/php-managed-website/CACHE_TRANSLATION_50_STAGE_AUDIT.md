# ممیزی ۵۰ مرحله‌ای کش و ترجمه — ۳۰ دسامبر ۲۰۲۶

شاخه: `audit/multilingual-cache-60-stage`  
PR: #18 (Draft)  
دامنه: صف ترجمه، HTML زبان‌های مقصد، شناسه سکشن، حافظه ترجمه، کش فایل، تحویل `static.php` و fragmentهای مشترک.

## قواعد گزارش
- «تمام شد» یعنی همان مرحله با کد/مسیر/آزمون مشخص بررسی شده؛ به‌تنهایی به معنی رفع مشکل نیست.
- «اصلاح شد» فقط وقتی ثبت می‌شود که کد تغییر کرده و آزمون مرتبط موفق باشد.
- «باز» یعنی نقص معماری یا نیازمند آزمون عملی باقی است.
- HTML عربی/انگلیسی موجود، داده‌های ترجمه و فایل‌های منتشرشده تا زمانی که مسیر جایگزین با آزمون snapshot/rollback ثابت نشده، نباید بازنویسی شوند.
- SEO خارج از صف ترجمه می‌ماند.

## مراحل ۱ تا ۱۰ — ممیزی مسیر موجود

1. **نقطه ورود ذخیره منبع فارسی** — تمام شد: `content_repository.php` پس از ذخیره JSON و SQL، `cms_multilingual_queue_source_change()` را در تراکنش فراخوانی می‌کند.
2. **انتشار و صف بازسازی** — تمام شد: تغییر محتوا در `mod_multilingual_build_queue` ثبت می‌شود؛ Worker صف را با batch محدود و قفل پردازش می‌کند.
3. **تولید HTML فارسی** — تمام شد: `cms_multilingual_build_source_entry()` JSON canonical را رندر و HTML فارسی و ledger هش را ذخیره می‌کند.
4. **رفتار صف برای ar/en** — تمام شد: در `cms_multilingual_process_queue_unlocked()`، job مقصد عمداً HTML را بازسازی نمی‌کند و منتظر ویرایش/دریافت HTML از GitHub می‌ماند. این دقیقاً مانع تولید خودکار مورد درخواست است.
5. **اعلان ترجمه** — تمام شد: Worker پس از ساخت فارسی، اعلان متنی با fingerprint کل محتوا می‌سازد؛ fingerprint فعلی سکشن/segment محور نیست.
6. **حافظه ترجمه** — تمام شد: جدول قدیمی `mod_multilingual_segment_memory` بازنشسته و حذف می‌شود؛ helperهای قدیمی segment/package نیز در قرارداد تست غایب‌اند. حافظه پایدار جدید وجود ندارد.
7. **هویت سکشن در صفحه‌ساز** — تمام شد: `builder.js` برای sectionها شناسه `section_id` می‌سازد و در HTML از `data-page-section-id` استفاده می‌کند؛ قرارداد ذخیره/انتقال آن باید تا JSON، renderer و HTML خروجی به‌صورت end-to-end اثبات شود.
8. **HTML سفارشی** — تمام شد: HTML سفارشی می‌تواند شناسه را از attribute بخواند یا شناسه تازه بسازد؛ تضمین پایداری شناسه در ویرایش‌های دستی و تغییر rootهای HTML هنوز اثبات نشده است.
9. **تحویل عمومی و shared fragments** — تمام شد: `static.php` HTML فایل‌شده را می‌خواند و header/footer زبان جاری را در زمان پاسخ جایگزین می‌کند؛ این طراحی از بازنویسی انبوه صفحات جلوگیری می‌کند.
10. **سیاست کش HTTP** — تمام شد: پاسخ عمومی `public, max-age=0, must-revalidate` و پاسخ دارای ابزار مدیریت `private, no-store` است. در `static.php` در مسیر بررسی‌شده ETag/If-None-Match وجود ندارد؛ بنابراین revalidation می‌تواند هر بار بدنه کامل را منتقل کند.

### یافته‌های قطعی این گروه
- ترجمه خودکار مقصد در صف فعلی پیاده‌سازی نشده است؛ job مقصد فقط به وضعیت done می‌رسد و HTML را تغییر نمی‌دهد.
- اعلان متنی، جایگزین حافظه ترجمه و reconciliation سکشن‌محور نیست.
- شناسه‌سازی builder شروع شده، اما تا زمانی که round-trip آن از JSON ذخیره‌شده تا HTML فارسی و مقصد تست نشود، نباید آن را قرارداد پایدار نهایی دانست.
- shared chrome در زمان پاسخ ترکیب می‌شود؛ ETag ترکیبی صفحه + shared fragments هنوز وجود ندارد.
- CI موفق روی commit قبلی، هیچ‌یک از این قابلیت‌های معماریِ هنوز پیاده‌نشده را اثبات نمی‌کند.

## مراحل ۱۱ تا ۲۰ — حفظ شناسه و حافظه ترجمه

11. **Round-trip شناسه سکشن از builder به JSON** — ممیزی تمام شد: `normalize()` شناسه `section_id` را نگه می‌دارد و `sync()` همان داده را در `source_json` ذخیره می‌کند؛ تأیید runtime فرم روی مرورگر staging هنوز لازم است.
12. **حفظ شناسه سکشن در sanitizer و renderer** — ممیزی تمام شد: sanitizer فقط الگوی امن را نگه می‌دارد و renderer برای سکشن ساختاریافته `data-page-section-id` را از JSON تولید می‌کند؛ تست PHP موجود این قرارداد را بررسی می‌کند.
13. **شناسه پایدار برای HTML سفارشی** — ممیزی تمام شد: renderer شناسه را روی ریشهٔ HTML سفارشی قرار می‌دهد؛ یک regression test برای حفظ markup و شناسه به `content_renderer_test.php` اضافه شد. نتیجه CI همین commit در انتظار است.
14. **شناسه segment متن** — ممیزی تمام شد؛ پیاده‌سازی وجود ندارد. text nodeها شناسهٔ مستقل پایدار ندارند.
15. **fingerprint مستقل هر سکشن** — ممیزی تمام شد؛ fingerprint عملیاتی فعلی در اعلان ترجمه کل منبع است، نه هر سکشن.
16. **fingerprint مستقل متن و attribute قابل ترجمه** — ممیزی تمام شد؛ کلید/هش پایدار segment در حافظه وجود ندارد.
17. **schema حافظه ترجمه جدید و versioned migration** — ممیزی تمام شد؛ schema جدید وجود ندارد و جدول قدیمی عمداً بازنشسته شده است.
18. **ثبت ترجمه تأییدشده برای ar و en به‌صورت جداگانه** — ممیزی تمام شد؛ ذخیره‌سازی segment تأییدشده برای هر locale وجود ندارد.
19. **عدم استفاده مجدد از ترجمه با fingerprint منبع متفاوت** — ممیزی تمام شد؛ چون حافظهٔ segment جدید وجود ندارد، این کنترل هنوز قابل اجرا نیست.
20. **حذف/بایگانی امن segmentهای منبع حذف‌شده بدون از دست دادن تاریخچه** — ممیزی تمام شد؛ سیاست retention برای حافظهٔ جدید باید همراه schema طراحی شود.

## مراحل ۲۱ تا ۳۰ — بازسازی مقصد بدون از دست رفتن ترجمه

21. **تولید skeleton مقصد از HTML فارسی جاری** — ممیزی تمام شد؛ مسیر تولید skeleton خودکار وجود ندارد. اعلان، مسیر مبدأ و مقصد را می‌دهد و HTML مقصد را به‌صورت دستی نگه می‌دارد.
22. **تطبیق سکشن با ID پایدار** — ممیزی تمام شد؛ validator ساختار کل HTML را مقایسه می‌کند، اما reconciliation بر اساس `data-page-section-id` ندارد.
23. **جایگزینی کامل سکشن هنگام تغییر ساختار همان سکشن** — ممیزی تمام شد؛ هیچ جایگزینی خودکار سکشن وجود ندارد.
24. **حفظ ترجمه سکشن‌های بدون تغییر** — ممیزی تمام شد؛ حافظه/fingerprint سکشن وجود ندارد تا ترجمه‌های بدون تغییر را بازیابی کند.
25. **جایگزینی متن تغییرکرده با متن فارسی pending در HTML مقصد** — ممیزی تمام شد؛ متن مقصد خودکار به متن فارسی جدید تبدیل یا علامت‌گذاری نمی‌شود.
26. **حفظ ترجمه segmentهای ثابت درون سکشن تغییرکرده** — ممیزی تمام شد؛ segment memory و الگوریتم merge وجود ندارد.
27. **حفظ attributeها و URLها و placeholderها** — ممیزی تمام شد؛ validator فعلی ساختار، attributeهای محافظت‌شده و tokenها را مقایسه می‌کند، اما این اعتبارسنجی جایگزین تولید HTML مقصد نیست.
28. **حفظ ترتیب و nesting تگ‌ها** — ممیزی تمام شد؛ مقایسهٔ ساختار header/main/footer و fragmentها وجود دارد؛ تطبیق دقیق سکشن‌محور هنوز وجود ندارد.
29. **علامت‌گذاری ترجمه ناقص و جلوگیری از انتشار مقصد** — ممیزی تمام شد؛ sync مقصد فقط پس از تطبیق fingerprint منبع جاری، localized validation و structural validation فایل را promote می‌کند؛ اعلان قدیمی تا رسیدن revision معتبر باز می‌ماند.
30. **اتمیک بودن تعویض HTML مقصد و rollback نسخه قبلی** — ممیزی تمام شد: helper `cms_multilingual_write_html()` فایل موقت، flush/fsync و rename اتمیک دارد؛ با این حال rollback پس از موفقیت rename و شکست SQL به‌صورت transaction یکپارچه نیست و باید در طراحی reconciliation جدید پوشش داده شود.

## مراحل ۳۱ تا ۴۰ — صف، GitHub و shared chrome

31. **اتصال worker به reconciliation مقصد** — ممیزی تمام شد؛ worker صف را پردازش می‌کند اما برای `entry + ar/en` عمداً HTML را بازسازی نمی‌کند. اتصال reconciliation هنوز پیاده نشده است.
32. **Idempotency صف و عدم تکثیر job** — ممیزی تمام شد؛ unique key/status و lock و stale-job recovery وجود دارد؛ race واقعی reconciliation مقصد هنوز قابل آزمون نیست چون آن مسیر وجود ندارد.
33. **عدم اعتبارسنجی/نشر job منسوخ پس از تغییر مجدد منبع** — ممیزی تمام شد؛ sync مقصد fingerprint کل منبع و marker را کنترل می‌کند و revision قدیمی را promote نمی‌کند؛ الگوریتم segment delta باز است.
34. **نسخه‌بندی خروجی و منبع در هر job** — ممیزی تمام شد؛ queue row علت/locale/target و fingerprint در notice/artifact دارد، اما version snapshot مستقل برای هر سکشن/segment ندارد.
35. **ارسال اعلان delta به‌جای fingerprint کل صفحه** — ممیزی تمام شد؛ notice شامل fingerprint کل منبع و مسیرهای فایل است، نه فهرست delta قطعه‌ها.
36. **دریافت HTML مقصد و ثبت حافظه فقط پس از اعتبارسنجی** — ممیزی تمام شد؛ دریافت GitHub، بررسی HTML، marker، localization و ساختار قبل از ذخیره انجام می‌شود؛ حافظه segment تأییدشده ثبت نمی‌شود.
37. **پشتیبانی مستقل ar/en و جلوگیری از تداخل locale** — ممیزی تمام شد؛ entry و artifact با locale مجزا نگهداری می‌شوند و منطق مقصد از locale همان رکورد استفاده می‌کند.
38. **ترجمه header/footer به‌عنوان fragmentهای مستقل با ID پایدار** — ممیزی تمام شد؛ shared chrome مستقل ساخته می‌شود، اما HTML header/footer از segment index استفاده می‌کند، نه ID پایدار fragment.
39. **ترجمه menu و language switcher بدون بازنویسی تمام صفحات** — ممیزی تمام شد؛ shared chrome در زمان build/serve ترکیب می‌شود و page rebuild انبوه لازم نیست؛ ولی مسیر نوشتن/تأیید ترجمه‌های جدول shared در پنل فعلی پیدا نشد و باید تکمیل شود.
40. **حفظ کامل ترجمه‌های فعلی در مهاجرت و فعال‌سازی مرحله‌ای** — ممیزی تمام شد؛ sync فعلی HTML مقصد را تا marker منطبق نگه می‌دارد، اما migration حافظهٔ جدید و آزمون snapshot/rollback داده‌های واقعی هنوز وجود ندارد.

## مراحل ۴۱ تا ۵۰ — کش، انتشار و پذیرش نهایی

41. **fingerprint ترکیبی HTML صفحه + shared header/footer** — باز.
42. **ETag/If-None-Match برای پاسخ عمومی پس از composition** — اصلاح شد: ETag از HTML نهایی بعد از جایگذاری shared fragments محاسبه می‌شود؛ تست واحد validator افزوده و PHP CI موفق شده است.
43. **پاسخ 304 صحیح برای GET/HEAD و حذف Content-Length نامعتبر** — اصلاح شد: فقط GET/HEAD عمومی با validator منطبق پاسخ 304 می‌گیرند و Content-Length/Type حذف می‌شود؛ CI PHP موفق، Windows/browser هنوز در حال اجرا.
44. **عدم cache پاسخ خصوصی و ابزار مدیریت** — اصلاح شده در شاخه؛ ETag برای پاسخ دارای ابزار مدیریت عمداً صادر نمی‌شود و private/no-store حفظ شده است.
45. **invalidate کردن نسخه کش پس از تغییر فایل صفحه** — اصلاح شد در سطح HTTP: ETag از بایت‌های HTML نهایی محاسبه می‌شود؛ تغییر صفحه hash/ETag را عوض می‌کند و Cache-Control عمومی revalidation را اجباری می‌کند. رفتار CDN آنلاین هنوز بازِ هاست است.
46. **invalidate کردن shared fragments بدون rebuild انبوه** — اصلاح شد در سطح HTTP: چون ETag پس از composition header/footer محاسبه می‌شود، تغییر shared fragment بدون بازسازی هزاران صفحه ETag را عوض می‌کند؛ CDN واقعی هنوز بازِ هاست است.
47. **عدم انتشار مقصد دارای متن فارسی pending یا segment ناقص** — ممیزی تمام شد: sync مقصد فقط با marker fingerprint جاری و پس از localization/structure validation draft را promote می‌کند؛ الگوریتم segment pending هنوز وجود ندارد.
48. **تست regression حفظ ترجمه‌های فعلی با fixture چند سکشنی** — در حال تکمیل: primitive خالص `cms_multilingual_reconcile_section_records()` و تست چندسکشن اضافه شده؛ تست‌های PHP در CI push در حال اجرا هستند. هنوز به جدول حافظه و Worker متصل نشده و بنابراین پذیرش end-to-end کامل نیست.
49. **تست نصب/ارتقا و concurrency روی MariaDB و Windows** — باز برای schema/worker جدید؛ CI موجود این معماری پیاده‌نشده را پوشش نمی‌دهد.
50. **پذیرش نهایی روی staging همسان هاست، سپس انتشار قابل بازگشت** — باز؛ staging همسان هاست و دسترسی cPanel از این محیط وجود ندارد.

## کارهای اجرایی بعدی به ترتیب وابستگی
1. تست round-trip شناسه سکشن از builder → JSON → renderer → HTML را بساز و پایدار کن.
2. طراحی migration حافظه ترجمه جدید با کلیدهای source/locale/section/segment/fingerprint و وضعیت approval؛ بدون نام یا وابستگی به جدول منسوخ.
3. پیاده‌سازی تولید draft مقصد و reconciliation فقط روی fixture آزمایشی؛ snapshot و hash HTML قبلی باید حفظ شود.
4. افزودن آزمون تغییر متن، تغییر ساختار یک سکشن، حذف/اضافه سکشن، دو زبان، retry و crash.
5. پس از اثبات ترجمه‌های حفظ‌شده، اتصال محدود worker به یک برگه آزمایشی؛ سپس rollout مرحله‌ای.
6. افزودن ETag بر اساس HTML نهایی پس از ترکیب shared fragments و آزمون 304، بدون cache کردن پاسخ خصوصی.
7. تست HTTP واقعی Apache/CDN و مقایسه رفتار XAMPP با هاست قبل از merge/deploy.

**وضعیت:** مراحل ۱ تا ۱۰ ممیزی شده‌اند؛ از آن‌ها فقط سیاست private/no-store اصلاح قبلی دارد. مراحل ۱۱ تا ۵۰ هنوز باز هستند و نباید به‌عنوان تکمیل‌شده گزارش شوند.


## ثبت اجرای مرحله‌ای

- **مرحله‌های ۱ تا ۲۰: ممیزی تمام شد.** این به معنی تکمیل اصلاحات نیست؛ مراحل ۱ تا ۱۳ مسیر شناسه/renderer را بررسی کردند و یک regression test برای HTML سفارشی اضافه شد. مراحل ۱۴ تا ۲۰ نبود حافظه و شناسه segment را به‌عنوان نقص معماری قطعی ثبت کردند.
- commit تست شناسهٔ HTML سفارشی: `208683cfd3535a100265d2538189a1f230722a11`؛ CI آن هنگام ثبت این گزارش هنوز در حال اجرا بود.
- **مرحلهٔ بعدی: ۲۱ تا ۳۰** — طراحی reconciliation مقصد و سیاست انتشار draft، با fixtureهای چندسکشن و snapshot از HTML مقصد موجود.

- **مرحله‌های ۲۱ تا ۳۰: ممیزی تمام شد.** نقص اصلی تولید/reconcile خودکار سکشن مقصد تأیید شد؛ validator و atomic file writer موجودند، اما حافظه و merge سکشن‌محور وجود ندارد.


- **مرحله‌های ۳۱ تا ۴۰: ممیزی تمام شد.** صف، sync، marker منبع، shared table و مسیرهای admin بررسی شدند؛ نقص مهم shared translation workflow و نبود writer قابل دسترس ثبت شد.
- **مرحله‌های ۴۱ تا ۴۴: اصلاح کش انجام شد.** ETag نهایی و پاسخ 304 به `static.php` اضافه شد؛ helper و تست واحد اضافه شدند. روی commit فعلی PHP 8.5، module، MariaDB، SEO، builder، sync و public UI موفق‌اند؛ Windows و browser در زمان ثبت هنوز در حال اجرا هستند.
- commitهای کد این بخش: `c342664` (ETag helper)، `8dbfeab` (static response)، `076e90d` (test).


- **مرحله‌های ۴۵ تا ۴۷: ممیزی/اصلاح کد تمام شد.** ETag خروجی نهایی تغییر صفحه و shared chrome را پوشش می‌دهد؛ مقصد stale تا رسیدن ترجمهٔ revision جاری promote نمی‌شود.
- **مراحل ۴۸ تا ۵۰ باز هستند** و به حافظه/reconciliation و staging واقعی وابسته‌اند.
- ETag به‌صورت weak صادر می‌شود و `Vary: Accept-Encoding` دارد تا فشرده‌سازی Apache/PHP باعث strong-validator نادرست نشود. تست helper شامل strong/weak/wildcard/list و ورودی نامعتبر است.
- آخرین commit کد/test: `e2f3f11239608b88564d40be0461ff85d8b96813`. نتیجهٔ CI همین SHA هنوز در GitHub ظاهر نشده؛ تا ثبت نتیجه، اصلاح کش را «تست‌شده» اعلام نمی‌کنم.


## یافتهٔ تکمیلی shared translation و CI — ۳۰ دسامبر ۲۰۲۶

- بازبینی `module.php`, `translation_service.php`, `module.json` و مسیرهای admin نشان داد جدول `mod_multilingual_shared` ساخته و از آن خوانده می‌شود، اما در این مسیرها هیچ عملیات INSERT/UPDATE برای ثبت ترجمهٔ shared پیدا نشد؛ endpointهای قدیمی shared import/export نیز HTTP 410 برمی‌گردانند. بنابراین باید مسیر نوشتن/تأیید shared translation از نو طراحی شود و صرف وجود جدول، گردش کاری کامل محسوب نمی‌شود.
- کلید HTMLهای shared برای متن و attribute از index ترتیبی DOM ساخته می‌شود (مثل `:0`, `:1`)، نه ID پایدار node. اضافه/حذف متن پیش از یک node می‌تواند indexهای بعدی را جابه‌جا کند؛ source_hash جلوی استفاده از ترجمه با متن متفاوت را می‌گیرد، اما contextهای یکسان و هم‌متن هنوز ممکن است mapping اشتباه داشته باشند. پیش از تغییر کلیدها باید migration سازگار با داده‌های قدیمی طراحی شود.
- ETag helper و پاسخ 304 در commitهای `c342664`, `8dbfeab`, `dc11935`, `06643e0`, `e2f3f11` افزوده شدند. PHP tests، PHP module، Windows، builder JS، SEO editor، public UI و site sync برای SHA `e2f3f11239608b88564d40be0461ff85d8b96813` موفق گزارش شدند. اجرای MariaDB و browser در تلاش مجدد هنگام مشاهده در حال اجرا بود؛ برخی jobهای قبلی cancelled شدند، بنابراین ماتریس نهایی هنوز سبز کامل اعلام نمی‌شود.
- شاخهٔ PR هنوز Draft است. ETag پاسخ عمومی weak است، `Vary: Accept-Encoding` دارد و پس از composition کامل محاسبه می‌شود؛ پاسخ دارای ابزار مدیریت از این مسیر عبور نمی‌کند و `private, no-store` باقی می‌ماند.

- **شروع مرحلهٔ ۴۸:** helper خالص reconciliation اضافه شد. فقط سکشنی حفظ می‌شود که شناسه و fingerprint منبع آن دقیقاً با حافظهٔ تأییدشده برابر باشد؛ سکشن تغییرکرده/جدید با HTML فارسی و وضعیت pending برمی‌گردد؛ سکشن حذف‌شده از منبع از خروجی حذف می‌شود. هیچ فایل منتشرشده یا ردیف دیتابیسی را تغییر نمی‌دهد.
- commit helper/test: `8e8c84087be28739d1b7d3f9247d7f04bec6a02d`, `056e374b4d39548f9fc7f927229279bb9a33cfcc`, `972387d30c94f15ee4e3d774177897ff76140a00`.


## اصلاح ایمنی ارتقای ماژول و نتیجهٔ آزمون‌ها — ۳۰ دسامبر ۲۰۲۶

### خطر حذف ترجمه‌های موجود
- در `module.php` یک routine یک‌باره با کلید `reset-ar-en-generated-html-v1` وجود داشت که در صورت نبود marker، فایل‌های HTML زبان‌های ar/en را پیمایش و حذف می‌کرد، رکوردهای ترجمه را به draft برمی‌گرداند، html_hash/published_at را خالی می‌کرد و artifactهای GitHub را پاک می‌کرد.
- این routine با الزام حفظ ترجمه‌های فعلی تعارض مستقیم داشت. از مسیر upgrade حذف شد؛ ارتقای ماژول اکنون فایل‌های HTML مقصد و وضعیت انتشار را پاک نمی‌کند. صف rebuild و shared chrome همچنان می‌توانند کارهای لازم را enqueue کنند، اما فایل مقصد تا reconciliation معتبر جایگزین نمی‌شود.
- guard در `module_test.php` و آزمون واقعی lifecycle در `Tools/akam/test_mariadb_migrations.php` به قرارداد حفظ وضعیت انتشار تغییر کردند.

### نتیجهٔ CI روی commit `ebeb5a62aa91ade2f72a4aad115a2701cf7e0335`
- PHP 8.5 lint و isolated tests: موفق.
- PHP module checks: موفق.
- MariaDB 10.11 و 11.4: موفق.
- SEO editor، site sync، builder JavaScript و public UI: موفق.
- Windows، browser و expanded UI: در زمان آخرین مشاهده در حال اجرا؛ هنوز ماتریس کامل نهایی نیست.

### پیشرفت مرحله‌ها
- **مرحلهٔ ۴۸:** helper خالص reconciliation و fixture چندسکشن اضافه و در PHP CI تأیید شد؛ اما اتصال آن به schema حافظه، دریافت ترجمه و Worker هنوز باز است، پس مرحله end-to-end تمام نشده است.
- **مرحلهٔ ۴۹:** آزمون upgrade lifecycle در هر دو MariaDB پس از حذف reset مخرب موفق شد؛ schema حافظهٔ جدید و concurrency آن هنوز پیاده نشده است.
- **مرحلهٔ ۵۰:** پذیرش staging همسان هاست و تست واقعی HTTP/rollback همچنان باز است.

**هیچ‌یک از این commitها به main یا هاست زنده منتقل نشده‌اند.**


### تکمیل ماتریس CI برای commit کد `ebeb5a62aa91ade2f72a4aad115a2701cf7e0335`
در بررسی نهایی، هر ۱۰ workflow مربوط به همان commit با `completed/success` تمام شدند: PHP syntax/tests، PHP module، MariaDB integration، Windows، builder JS، public UI، browser tests، expanded UI/SEO، SEO editor و site sync. این نتیجه فقط کد/تست‌های همان commit را تأیید می‌کند؛ staging و هاست production را تأیید نمی‌کند.


## شروع حافظهٔ سکشن‌محور جدید — نسخهٔ 1.18.58

- جدول مستقل `mod_multilingual_section_memory` اضافه شد؛ جدول قدیمی `mod_multilingual_segment_memory` احیا نشده است.
- کلید یکتا: source content + locale + section ID + source fingerprint؛ هر revision منبع تاریخچهٔ مستقل دارد. رکورد شامل HTML فارسی، HTML ترجمه، وضعیت pending/approved/superseded، hash ترجمه و اطلاعات تأیید است.
- جدول در نصب تازه و ارتقای ماژول ساخته می‌شود؛ هیچ ردیف یا فایل ترجمهٔ قبلی پاک نمی‌شود. نسخهٔ ماژول به `1.18.58` رسید.
- آزمون واقعی MariaDB برای ایجاد schema در نصب و ارتقا در هر دو نسخهٔ 10.11 و 11.4 موفق شد. PHP lint و isolated tests و module contract نیز موفق شدند.
- هنوز هیچ worker یا import/export فعالی به این جدول وصل نشده است؛ تا تکمیل writer/reader، extraction سکشن و staging مقصد، این جدول صرفاً زیرساخت امن و بدون اثر بر صفحات منتشرشده است.


## اتصال حافظه به ذخیره و دریافت ترجمه — ۳۰ دسامبر ۲۰۲۶

- `content_repository.php` اکنون هنگام create/update شناسهٔ پایدار برای سکشن‌های فاقد ID تولید می‌کند؛ IDهای صریح حفظ می‌شوند و برای legacy edit در صورت تطبیق نوع و index از ID قبلی استفاده می‌شود. تست create/update، ID یکتا و رد ID تکراری/نامعتبر را پوشش می‌دهد.
- `cms_multilingual_extract_section_records()` HTML فارسی renderشده را فقط وقتی می‌پذیرد که هر عنصر مستقیم `main` یک `data-page-section-id` یکتا داشته باشد؛ صفحات legacy بدون شناسه به‌صورت حدسی تبدیل نمی‌شوند.
- reader/writer حافظه اضافه شد: ثبت revision منبع به‌صورت pending، تأیید ترجمه با بررسی locale/ID/hash/توکن‌های محافظت‌شده، و بارگذاری فقط fingerprint دقیق تأییدشده. هنگام read نیز hash و ترجمه دوباره اعتبارسنجی می‌شوند.
- `cms_multilingual_section_memory_reconcile()` فقط ترجمهٔ exact-revision را حفظ می‌کند؛ سکشن تغییرکرده را از فارسی pending می‌سازد و history نسخهٔ قبلی را نگه می‌دارد.
- در sync دریافت HTML از GitHub، پس از تطبیق marker منبع جاری و عبور localization و ساختار کامل صفحه، سکشن‌های صفحه (نه مقاله) به‌صورت اتمیک در حافظه ثبت و تأیید می‌شوند. اگر صفحه legacy یا شناسه‌ها ناقص باشند، capture صرفاً skip می‌شود و sync قبلی ادامه پیدا می‌کند.
- تست MariaDB برای capture معتبر و fallback صفحهٔ legacy اضافه شده است. در commit `a26793bfad6d14ac9628972a07693ee0fe844b30` PHP syntax/tests، module checks، MariaDB 10.11/11.4، SEO editor، builder JS و public UI موفق شدند؛ Windows، browser و expanded UI هنوز در حال اجرا بودند.
- **محدودیت باقیماندهٔ اصلی:** Worker هنوز از حافظه برای ساخت draft HTML مقصد استفاده نمی‌کند؛ هیچ pending HTML منتشر یا جایگزین HTML زنده نمی‌شود. اتصال این مرحله نیازمند طراحی draft خصوصی و مسیر بازبینی/تأیید است.
- **shared chrome هنوز باز است:** جدول `mod_multilingual_shared` هنوز مسیر نوشتن/تأیید ندارد و کلیدهای text/attribute در آن index-based هستند. حافظهٔ سکشن فعلی فقط صفحه را پوشش می‌دهد.


## پیش‌نویس خصوصی سکشن‌ها و مسیر بازبینی — ۳۰ دسامبر ۲۰۲۶

- پردازش صف مقصد برای برگه‌ها اکنون HTML فارسی جاری را از خروجی تأییدشده می‌خواند، revisionهای سکشن را با حافظه تطبیق می‌دهد و یک HTML کامل پیش‌نویس در فضای خصوصی می‌سازد. سکشن‌های تأییدشده با ترجمهٔ معتبر می‌مانند؛ سکشن‌های تغییرکرده/جدید با HTML فارسی در وضعیت pending قرار می‌گیرند.
- پوستهٔ پیش‌نویس از HTML مقصد موجود گرفته می‌شود تا head، هدر و فوتر قبلی حفظ شوند؛ فقط محتوای main در کپی خصوصی جایگزین می‌شود. فایل منتشرشده، `html_hash` و status برگه دست‌نخورده می‌مانند.
- مسیر خصوصی در `pending_body_html_path` ثبت می‌شود. تنظیمات > زبان‌ها فهرست پیش‌نویس‌ها و شناسهٔ سکشن‌های pending را نمایش می‌دهد؛ endpoint دانلود فقط با `settings.manage`، مسیر ثابت و بررسی symlink اجازهٔ دانلود attachment با `private, no-store` می‌دهد.
- منوی «ترجمه‌ها» به تب صحیح تنظیمات زبان‌ها هدایت می‌شود. پس از دریافت HTML ترجمه‌شدهٔ معتبر و هم‌اثر با منبع جاری، مسیر pending پاک و فایل خصوصی با الگوی محدودشده پاک‌سازی می‌شود.
- اگر صفحهٔ قدیمی شناسهٔ کامل سکشن نداشته باشد، صف به مسیر ترجمهٔ دستی قبلی برمی‌گردد؛ هیچ شناسه‌ای حدس زده نمی‌شود و صفحهٔ منتشرشده تغییر نمی‌کند.
- آزمون MariaDB هر دو نسخه 10.11 و 11.4 ساخت draft خصوصی، حفظ یک سکشن تأییدشده، pending ماندن سکشن تغییرکرده، عدم تغییر فایل زنده و ثبت مسیر خصوصی را تأیید کرد.
- **محدودهٔ باز:** این مسیر فعلاً برای برگه‌های page-builder است. مقالات، shared header/footer/menu و ارسال خودکار draft به GitHub هنوز کامل نیستند. همچنین آزمون race دو Worker هم‌زمان و پذیرش staging آنلاین باز است.

### وضعیت بازبینی مراحل ۴۸ تا ۵۰
- **۴۸ — چرخهٔ سکشن برگه‌ها:** extraction، memory read/write، queue، private draft، download و capture از GitHub پیاده و آزمون شده‌اند؛ مرحله برای برگه‌های دارای ID کامل است، اما برای article/shared تعمیم کامل نشده است.
- **۴۹ — schema و migration حافظه:** نصب/ارتقا و رفتار revision در MariaDB 10.11/11.4 موفق است؛ آزمون رقابت هم‌زمان Worker و deadlock/retry اختصاصی همچنان باز است.
- **۵۰ — پذیرش نهایی:** CI کد را بررسی می‌کند؛ هاست آنلاین، cPanel، آپلود واقعی، فایکون، cache/CDN، backup/restore و rollback هنوز باید در staging همسان هاست تأیید شوند.


## ترجمهٔ اجزای مشترک — ۳۰ دسامبر ۲۰۲۶

- مسیر ذخیرهٔ ترجمهٔ مشترک اضافه شد: کلید باید در registry ماژول ثبت شده باشد، متن فارسی باید با مقدار جاری همان کلید برابر باشد، locale باید فعال باشد و ترجمه از نظر زبان و توکن‌های محافظت‌شده اعتبارسنجی می‌شود.
- ذخیره در `mod_multilingual_shared` با source_hash دقیق انجام می‌شود و فقط صف بازسازی shared-chrome همان locale را فعال می‌کند.
- در مدیریت > تنظیمات > زبان‌ها، ویرایشگر تاشو برای عبارت‌های مشترک هدر، فوتر، منو، عنوان منوها، برچسب‌های ناوبری و HTML سفارشی اضافه شد. endpoint ذخیره به POST، CSRF و مجوز `settings.manage` محدود است.
- آزمون MariaDB برای ذخیرهٔ ترجمهٔ کلید `nav:menu_toggle`، خواندن مقدار تأییدشده، ایجاد صف shared-chrome و رد متن منبع stale اضافه شد؛ هر دو نسخهٔ MariaDB 10.11 و 11.4 موفق شدند.
- **محدودیت باقیمانده:** کلیدهای متن و attribute در HTML سفارشی هنوز بر اساس ترتیب nodeها هستند؛ source_hash جلوی استفاده از ترجمهٔ متن متفاوت را می‌گیرد، اما درج/حذف node ممکن است ترجمه‌های بعدی را نیازمند ثبت دوباره کند. شناسهٔ پایدار مبتنی بر markup برای HTML سفارشی هنوز لازم است.
- ترجمهٔ shared فعلاً از پنل مدیریت ذخیره می‌شود؛ واردکردن خودکار HTML ترجمه‌شدهٔ header/footer از GitHub و یکپارچه‌کردن شمارندهٔ آن با شمارندهٔ سفارش‌های صفحه/مقاله هنوز باز است.


## تأیید CI پس از پیاده‌سازی سکشن و shared translation

روی commit کد `0a471b2b1e841b1aaeedd531de966122f4e036f2` هر ۱۰ workflow مربوط به PR شمارهٔ ۱۸ با `completed/success` تمام شدند: PHP syntax/tests، Windows PHP/Node، PHP module checks، MariaDB 10.11 و 11.4، public UI، browser Chromium/Firefox/WebKit، expanded UI/SEO، SEO editor، builder JavaScript و site synchronization. تغییر بعدی فقط مستندات PR/ممیزی بوده و کد اجرایی را تغییر نداده است.

**این نتیجه فقط CI مخزن را تأیید می‌کند؛ تأیید آپلود، فایکون، مجوزها، کش/CDN و دیتابیس روی هاست زنده نیست.**


## ادامهٔ ممیزی — رفع شکست‌های واقعی CI و محافظت از داده‌ها

- **حفاظت از ترجمه‌های منتشرشده هنگام upgrade:** بلوک بازسازی مخرب که در صورت نبود marker نسخه می‌توانست HTML مقصد را پاک و وضعیت انتشار را reset کند، از lifecycle upgrade حذف شد. اکنون upgrade صف reconciliation را می‌سازد ولی خروجی‌های منتشرشدهٔ ar/en را دست‌نخورده نگه می‌دارد. جایگزینی باید بعداً به‌صورت staged + validated + atomic انجام شود.
- **CI regression شمارهٔ ۱ (cache contract):** تست به الگوی قدیمی `str_replace($headerMarker` وابسته بود، درحالی‌که کد واقعی هر دو marker را با آرایه جایگزین می‌کند. قرارداد تست به کد فعلی اصلاح شد؛ رفتار ETag بعد از composition حفظ است.
- **CI regression شمارهٔ ۲ (media protection):** تولیدکنندهٔ `.htaccess` در `media_storage.php` قوانین cache/security موجود در `akampack/media/.htaccess` را در متن مورد انتظار لحاظ نمی‌کرد؛ بنابراین همگام‌سازی رسانه به‌جای پذیرش فایل محافظت‌شدهٔ خود پروژه، خطا می‌داد. قوانین `Cache-Control`, `nosniff` و `Cross-Origin-Resource-Policy` به template اضافه و quoting آن اصلاح شد.
- آخرین commit ثبت‌شده: `f1ec517a989474c8114eedfef9e9f284a5f6b943`. در زمان این ثبت هنوز run تازهٔ CI برای این SHA در GitHub ظاهر نشده بود؛ این دو اصلاح را تا اجرای مجدد تست‌ها «موفق» اعلام نمی‌کنم.
- **محدودیت مهم:** هنوز هیچ اتصال اجرایی بین reconciliation سکشن‌ها، حافظهٔ ترجمهٔ تأییدشده و worker صف برقرار نشده است. بنابراین تولید خودکار HTML مقصد برای صفحات موجود فعال نشده و این کار عمداً انجام نشده تا ترجمه‌های فعلی از بین نروند.


## ادامهٔ ممیزی — اصلاح تشخیص فایل حفاظت مدیا و CI — ۳۰ دسامبر ۲۰۲۶

- روی HEAD قبلی e33264d703d308b3803513d2d4aea34cc62224d3، CI دوباره اجرا شد. سه workflow شکست خوردند: PHP isolated tests، site-sync، و Windows.
- علت قطعی PHP و site-sync از لاگ هر دو مشخص شد: cms_media_storage_directories() فایل akampack/media/.htaccess خود مخزن را رد می‌کرد، چون مقایسهٔ بایت‌به‌بایت، commentها و خطوط خالی مستنداتی را هم جزو قانون اجرایی حساب می‌کرد. قوانین اجرایی فایل واقعی با قواعد مورد انتظار یکسان بودند.
- اصلاح در commit ff15611d22574d85e01b3b4bafb948b9497b540a: پیش از مقایسه، BOM، CRLF، commentهای خطی و خطوط خالی نادیده گرفته می‌شوند و فقط directiveهای فعال با هم مقایسه می‌شوند. مسیر مهاجرت همچنان فقط نسخهٔ قدیمی دقیق و شناخته‌شده را می‌پذیرد؛ فایل سفارشی/ناشناخته خودکار جایگزین نمی‌شود.
- این تغییر همگام‌سازی فایل محافظت‌شدهٔ فعلی پروژه را می‌پذیرد، اما هیچ دستور امنیتی اجرایی را حذف یا تضعیف نمی‌کند.
- در HEAD قبلی، Windows نیز همان تست site_sync_test.php را fail کرد (۵۷ تست از ۵۸ موفق، Node و syntax همگی موفق). لاگ دقیق شکست Windows نیز همین تست را نشان داد.
- runهای commit جدید در لحظهٔ ثبت هنوز در GitHub ظاهر نشده‌اند؛ بنابراین اصلاح را تا تکمیل CI «تأییدشده» نمی‌نامم.
- وضعیت انتشار: فقط branch audit/multilingual-cache-60-stage و PR Draft #18؛ main و هاست زنده تغییر نکرده‌اند.

## به‌روزرسانی وضعیت مراحل پس از اتصال حافظه و shared translation — ۳۰ دسامبر ۲۰۲۶

این بخش وضعیت‌های قدیمی‌تر همین سند را با وضعیت HEAD فعلی تکمیل می‌کند؛ برای آخرین وضعیت، این بخش ملاک است.

- **مرحله‌های ۱ تا ۲۰:** ممیزی مسیر شناسهٔ سکشن، ذخیرهٔ JSON، renderer و HTML انجام شده؛ شناسهٔ پایدار برای سکشن‌های builder در مسیر repository حفظ/تولید می‌شود و آزمون regression اضافه شده است.
- **مرحله‌های ۲۱ تا ۳۰:** برای برگه‌های دارای ID کامل، حافظهٔ revisionدار، reconciliation دقیق fingerprint، ساخت پیش‌نویس خصوصی و حفظ فایل منتشرشده اضافه شده است. پیش‌نویس فقط پس از اعتبارسنجی HTML مبدأ و دریافت ترجمهٔ معتبر می‌تواند وارد مسیر sync شود. جایگزینی فایل عمومی از مسیر workerِ صرفاً draft انجام نمی‌شود.
- **مرحله‌های ۳۱ تا ۴۰:** worker صف برای برگه‌های مقصد به تولید draft خصوصی وصل شده؛ دریافت HTML ترجمه‌شده از GitHub پس از marker، localization و ساختار کامل صفحه، حافظهٔ سکشن را ثبت می‌کند. مسیر نوشتن shared translation نیز از تنظیمات زبان‌ها اضافه شده و فقط shared chrome همان locale را refresh می‌کند. کلیدهای HTML سفارشی هنوز index-based هستند و این محدودیت عمداً با migration داده‌نشده تغییر نکرده است.
- **مرحله‌های ۴۱ تا ۴۷:** ETag پاسخ عمومی پس از composition کامل محاسبه می‌شود، weak validator و Vary: Accept-Encoding دارد، 304 فقط برای GET/HEAD و پاسخ عمومی است؛ پاسخ ابزار مدیریت private, no-store است. routeهای ریشه‌ای همچنان با مرجع canonical دیتابیس resolve می‌شوند تا فایل stale پس از unpublish ارائه نشود.
- **مرحلهٔ ۴۸:** چرخهٔ سکشن برای page-builderهایی که تمام سکشن‌های مستقیم wrapper شناسهٔ یکتا دارند، شامل extraction، memory read/write، queue، draft خصوصی، download و capture از GitHub پیاده و آزمون شده است. اصلاح اخیر استخراج/جایگزینی را با ساختار واقعی main > article.public-content > sections سازگار کرد. صفحهٔ legacy فاقد شناسه به مسیر ترجمهٔ دستی قبلی برمی‌گردد؛ مقاله هنوز draft سکشن‌محور ندارد.
- **مرحلهٔ ۴۹:** migration نصب/ارتقا برای حافظه در MariaDB 10.11 و 11.4 آزمون شده است. رقابت هم‌زمان دو worker و crash بین نوشتن فایل خصوصی و commit دیتابیس هنوز آزمون اختصاصی کامل ندارد.
- **مرحلهٔ ۵۰:** CI مخزن روی HEAD فعلی سبز است؛ پذیرش staging همسان هاست، تست Apache/cPanel/CDN، backup/restore و rollback واقعی انجام نشده است. بنابراین این مرحله از نظر production هنوز باز است.

### CI فعلی
HEAD شاخهٔ آزمایشی: d078203102d481f708bfebe63735ad923ec38bfa.
هر ۱۰ workflow با completed/success تمام شدند: PHP syntax/tests، PHP module، MariaDB integration، Windows، builder JS، public UI، browser tests، expanded UI/SEO، SEO editor و site sync.
این نتیجه جایگزین تست روی هاست زنده نیست.

### وضعیت انتشار
تمام تغییرات روی audit/multilingual-cache-60-stage و Draft PR #18 باقی مانده‌اند. main، دیتابیس production و فایل‌های هاست زنده تغییر نکرده‌اند. قبل از merge/deploy باید backup و staging واقعی انجام شود.
