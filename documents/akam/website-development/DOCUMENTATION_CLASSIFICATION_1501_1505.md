# گزارش مراحل ۱۵۰۱ تا ۱۵۰۵ — آماده‌سازی اجرای تکرارپذیر آزمون مرورگر

## ۱۵۰۱ — بررسی fixtureهای موجود
صفحات `mother-browser-test.html`، `mother-css-test.html` و `mother-page-integration.html` بررسی شدند. fixture اصلی گزارش وضعیت کلی و ۱۵ معیار responsive را در viewport جاری ثبت می‌کند؛ دو صفحه دیگر برای بررسی CSS و اتصال صفحه به هسته باقی می‌مانند.

## ۱۵۰۲ — ساخت runner مستقل Playwright
فایل `theme/tests/run_mother_playwright.py` اضافه شد. این ابزار:
- سرور HTTP موقت را فقط روی loopback اجرا می‌کند.
- Chrome نصب‌شده را در اولویت می‌آزماید و در حالت auto به Chromium نصب‌شده Playwright fallback می‌کند.
- fixture اصلی را در عرض‌های مرجع 320 تا 3840 CSS px باز می‌کند.
- نتیجه هر عرض، وضعیت معیارهای responsive، سرریز افقی و خطاهای JavaScript/console را به شکل JSON چاپ می‌کند.
- در صورت شکست تست یا خطای مرورگر، کد خروجی غیرصفر می‌دهد.

## ۱۵۰۳ — عدم تحمیل وابستگی یا دانلود خودکار
runner هیچ package یا browser را نصب نمی‌کند و برای اجرای آن باید Python Playwright و Chrome یا Playwright Chromium از قبل در همان محیط موجود باشند. این تصمیم از دانلود ناخواسته مرورگر و تغییر محیط توسعه جلوگیری می‌کند.

## ۱۵۰۴ — مستندسازی روش اجرا
دستورهای PowerShell برای Chrome و Chromium به `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md` اضافه شد. راهنمای `theme/README.md` نیز به runner و چک‌لیست ارجاع می‌دهد. محدودیت‌های آزمون خودکار و الزام بازبینی دستی صفحه‌کلید، screen reader، zoom، forced-colors، reduced-motion و ظاهر نیز صریح ثبت شد.

## ۱۵۰۵ — وضعیت اعتبارسنجی
فایل runner و مستندات آن در مخزن ثبت شدند. در این مرحله خود runner اجرا نشده است؛ بنابراین هیچ نتیجه Playwright، مرورگر یا responsive به‌عنوان موفق اعلام نمی‌شود. اجرای واقعی باید در محیط توسعه کاربر یا محیطی که Playwright و مرورگر در آن نصب است انجام و خروجی JSON آن بازبینی شود.

**دامنه این گزارش:** آماده‌سازی ابزار و مستندسازی اجرا؛ بدون تغییر در CSS/JS تولیدی و بدون افزودن وابستگی به صفحات سایت.
