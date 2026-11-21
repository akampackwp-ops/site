# گزارش مراحل ۱۵۰۶ تا ۱۵۱۰ — خودکارسازی آزمون هسته مشترک در CI

## ۱۵۰۶ — گسترش runner به fixtureهای مکمل
runner مرورگری علاوه بر آزمون تعاملی اصلی، دو fixture `mother-css-test.html` و `mother-page-integration.html` را نیز بارگذاری می‌کند. پاسخ HTTP، وجود body و خطاهای مرورگر ثبت می‌شوند.

## ۱۵۰۷ — کنترل درخواست‌ها و خطاهای منابع
تعداد درخواست‌ها، درخواست‌های خارج از سرور محلی، پاسخ‌های HTTP با وضعیت ۴۰۰ به بالا، خطاهای console و خطاهای JavaScript در خروجی JSON ثبت می‌شوند. هرکدام از این موارد باعث کد خروجی ناموفق خواهد شد. این کنترل فقط fixtureهای آزمون را پوشش می‌دهد، نه صفحات production.

## ۱۵۰۸ — افزودن GitHub Actions
workflow با نام `Mother UI browser tests` در مسیر `.github/workflows/mother-ui-browser-tests.yml` اضافه شد. اجرا با تغییر CSS/JS مادر، fixtureها و runner در push شاخه main و pull request فعال است و امکان اجرای دستی نیز دارد. محیط CI از Python 3.12، Playwright و Chromium استفاده می‌کند.

## ۱۵۰۹ — رفع اشکال پیکربندی CI
اولین اجرای workflow به‌دلیل فعال‌بودن cache pip در حالی شکست خورد که مخزن فایل `requirements.txt` یا `pyproject.toml` ندارد. لاگ واقعی job بررسی شد و تنظیم cache حذف شد؛ نصب Playwright مستقیماً در workflow انجام می‌شود. این شکست مربوط به مرحله setup Python بود و هنوز آزمون مرورگر اجرا نشده بود.

## ۱۵۱۰ — وضعیت اعتبارسنجی و مستندات
روش اجرای محلی و CI در `theme/README.md` و `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md` ثبت شد. این گزارش نیز در فهرست مستندات عمومی و فهرست اسناد آکام‌پک اضافه می‌شود.

**وضعیت CI:** پس از اصلاح cache، اجرای تازه workflow با commit مربوطه آغاز/در صف قرار گرفت. تا زمانی که نتیجه نهایی job دریافت و بررسی نشود، آزمون مرورگر موفق اعلام نمی‌شود. وضعیت را می‌توان در [GitHub Actions](https://github.com/akampackwp-ops/site/actions/workflows/mother-ui-browser-tests.yml) مشاهده کرد.

**دامنه تغییرات:** فقط runner آزمون، workflow و مستندات تغییر کرده‌اند؛ CSS و JavaScript تولیدی سایت تغییر نکرده‌اند.
