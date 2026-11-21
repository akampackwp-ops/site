# گزارش مراحل ۱۵۷۱ تا ۱۵۸۰ — پیوند پرش در بزرگ‌نمایی متن

## هدف
بررسی دسترس‌پذیری پیوند پرش فارسی/RTL در صفحهٔ باریک، زمانی که اندازهٔ متن افزایش پیدا می‌کند.

## تغییرات پیاده‌سازی
- آزمون Playwright به fixture مستقل پیوند پرش، سنجش اندازهٔ متن ۲۰۰٪ نسبت به computed font size پایه را افزود.
- آزمون واقعی ابتدا شکست خورد و نشان داد پیوند پرش در عرض ۲۴۰px با متن بزرگ‌شده از محدودهٔ قابل استفاده خارج می‌شود.
- در `theme/css/mother.css` برای `.ui-skip-link`، `max-inline-size: calc(100vw - 32px)` و `overflow-wrap: anywhere` افزوده شد تا متن در عرض موجود بشکند و پیوند از viewport بیرون نزند.
- آزمون اندازهٔ پایه را از computed style می‌خواند؛ در breakpoint موبایل این fixture مقدار پایه ۱۴px و مقدار ۲۰۰٪ برابر ۲۸px بود، نه ۳۲px.

## نتیجهٔ آزمون مرورگر
- Workflow: [44896083288](https://github.com/akampackwp-ops/site/actions/runs/44896083288)
- وضعیت نهایی: `completed / success`
- ۲۴ آزمون تعامل واقعی مرورگر موفق؛ هیچ تعامل ناموفقی باقی نماند.
- در آزمون ۲۰۰٪ متن و viewport ۲۴۰px: bounding box پیوند ۲۰۸px عرض داشت و داخل viewport باقی ماند؛ outline و offset نیز در محدوده بود.
- `scrollWidth` و `clientWidth` هر دو ۲۴۰px بودند؛ اسکرول افقی ناخواسته مشاهده نشد.
- آزمون‌های viewport و smoke نیز موفق بودند؛ خطای JavaScript، کنسول، پاسخ HTTP ناموفق و درخواست خارجی گزارش نشد.

## فایل‌های مرتبط
- `theme/css/mother.css`
- `theme/tests/run_mother_playwright.py`
- `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md`
- `documents/website-development/DEVELOPMENT_STANDARDS.md`

## محدودیت
این نتیجه مربوط به Chromium در CI و شبیه‌سازی افزایش اندازهٔ متن در fixture مستقل است؛ آزمون دستگاه واقعی، مرورگرهای دیگر، Lighthouse یا GTmetrix در این مرحله اجرا نشده‌اند.
