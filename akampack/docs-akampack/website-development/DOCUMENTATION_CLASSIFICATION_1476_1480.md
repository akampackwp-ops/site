# گزارش مراحل ۱۴۷۶ تا ۱۴۸۰ — ممیزی درخواست‌ها و تثبیت سیاست فونت

## ۱۴۷۶ — تفکیک نمونه‌های طراحی از سایت منتشرشده
درخت مخزن شامل ۴۰ نمونه HTML در `theme/1.html` تا `theme/40.html` و صفحات آزمون است؛ در snapshot بررسی‌شده هیچ فایل PHP یا ورودی متداول قالب WordPress مانند `functions.php`، `header.php` یا `front-page.php` وجود ندارد. بنابراین این مخزن مبنای کافی برای اعلام تعداد درخواست نسخه نهایی سایت یا روش enqueue تولیدی نمی‌دهد.

## ۱۴۷۷ — شناسایی و حذف دو ارجاع تکراری قطعی
- در `theme/7.html` ارجاع تکراری به `fa-refinements.css` حذف شد.
- در `theme/10.html` بارگذاری تکراری `fa-localize.js` حذف شد.
- نمونه‌های دیگری از وابستگی خارجی به Google Fonts، Font Awesome روی cdnjs/jsDelivr و Leaflet روی unpkg دارند؛ چون این‌ها صفحات مستقل در حال مقایسه‌اند، بدون انتخاب صفحه نهایی به‌صورت گروهی حذف نشدند.
- URLهای دامنه آکام‌پک که در محتوا یا داده نمونه آمده‌اند، درخواست قطعی شبکه شمرده نشده‌اند.

## ۱۴۷۸ — بازبینی JavaScript مادر
`theme/js/mother.js` در بررسی ایستا از `fetch`، `XMLHttpRequest`، dynamic import، Worker، timer و ساخت پویای `script/link/style` استفاده نمی‌کند. رویدادهای عمومی document یک‌بار ثبت می‌شوند و listenerهای اختصاصی فقط برای کنترل‌های معتبر ساخته می‌شوند. این نتیجه فقط درباره همین فایل است و جایگزین اندازه‌گیری Network کل صفحه نیست.

## ۱۴۷۹ — تثبیت سیاست موقت خانواده‌های فونت
در `theme/css/mother.css` هر ۱۹ تعریف `@font-face` حفظ شده‌اند: ۱۰ وزن Dana، هشت وزن Estedad و یک تعریف متغیر Yekan Bakh. انتخاب نهایی هنوز انجام نشده و هر سه خانواده تا پایان طراحی و مقایسه نمونه‌های واقعی باقی می‌مانند. استانداردهای عمومی عملکرد و توسعه اصلاح شدند تا حذف فونت صرفاً به دلیل استفاده‌نشدن فعلی توصیه نشود. تعریف `@font-face` بلااستفاده معمولاً به‌تنهایی درخواست دانلود ایجاد نمی‌کند.

## ۱۴۸۰ — ثبت محدودیت اندازه‌گیری
هیچ شمار قطعی برای درخواست‌های سایت زنده، هیچ امتیاز Lighthouse/GTmetrix و هیچ نتیجه Waterfall اعلام نشده است. پس از تثبیت ورودی‌های واقعی انتشار، درخواست‌ها باید برای هر قالب با ثبت تعداد URLها، originها، حجم انتقال، cache hit و منابع ثالث اندازه‌گیری شوند.

## فایل‌های بررسی‌شده یا تغییر‌یافته
- `theme/1.html` تا `theme/40.html` (ممیزی ساختار stylesheet/script/preload و دامنه‌های خارجی)
- `theme/7.html` و `theme/10.html` (حذف دو ارجاع تکراری)
- `theme/css/mother.css` (حفظ ۱۹ تعریف فونت و اصلاح توضیح بالای بخش)
- `theme/js/mother.js`
- `theme/tests/mother-page-integration.html` (فقط fixture آزمون، نه صفحه تولید)
- `documents/website-development/PERFORMANCE_STANDARDS.md`
- `documents/website-development/DEVELOPMENT_STANDARDS.md`
- `documents/akam/website-development/MOTHER_CSS_JS_ARCHITECTURE.md`

## محدودیت اعتبارسنجی
این مرحله ممیزی ایستا و مستندسازی است. مرورگر، DevTools Network، Lighthouse، GTmetrix و CI اجرا نشده‌اند. شمار درخواست نسخه تولیدی سایت از snapshot فعلی مخزن قابل استخراج نیست.
