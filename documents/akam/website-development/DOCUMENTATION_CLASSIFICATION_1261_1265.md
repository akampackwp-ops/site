# گزارش مراحل ۱۲۶۱ تا ۱۲۶۵ — رد NBSP و اصلاح ممیزی aria-controls

## رد NBSP در مسیر اتصال کنترل

1. تابع تولیدی `getUniqueTarget` و جداکننده‌های ASCII آن بازبینی شد.
2. مشخص شد helper آزمون NBSP را رد می‌کند، اما fixture مستقلی برای مسیر واقعی اتصال کنترل وجود نداشت.
3. fixture منفی با NBSP بین دو شناسه به HTML آزمون افزوده شد.
4. assertion مستقل اضافه شد تا کنترل با مقدار NBSP آماده‌سازی نشود؛ آزمون چندمقصدی ASCII حفظ شد.

## اصلاح ممیزی عمومی فهرست‌های aria-controls

1. ممیزی قبلی مقدار `aria-controls` را به‌صورت یک شناسه خام و با selector رشته‌ای بررسی می‌کرد؛ این روش با فاصله‌های پیرامونی مجاز در fixtureهای معتبر ناسازگار بود.
2. ممیزی عمومی اکنون از helper مشترک `hasValidIdRefs` استفاده می‌کند و تمام tokenها را با یکتایی مقصد بررسی می‌کند.
3. fixtureهای عمداً نامعتبر با `data-test-fixture-invalid` مشخص شده‌اند تا از ممیزی عمومی کنار بروند؛ آزمون‌های منفی اختصاصی آن‌ها همچنان برقرارند.
4. مقدار چندشناسه‌ای که همه مقصدهایش یکتا و موجودند از نظر ارجاع ARIA معتبر است، اما منطق عملیاتی `getUniqueTarget` برای اجزای تک‌پنلی همچنان آن را رد می‌کند.
5. fixture NBSP در گروه آزمون‌های منفی باقی می‌ماند و assertion مستقیم آماده‌نشدن کنترل را حفظ می‌کند.

## فایل‌های تغییرکرده

- `theme/tests/mother-browser-test.html`
- `theme/tests/mother-browser-test.js`
- `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md`
- `documents/akam/website-development/MOTHER_CSS_JS_ARCHITECTURE.md`
- سه README نمایه مستندات

## محدودیت

بررسی ایستا انجام شده است. مرورگر واقعی، CI و آزمون صفحه‌خوان اجرا نشده‌اند؛ بنابراین نتیجه runtime هنوز تأیید نشده است. CSS و JavaScript تولیدی تغییر نکردند؛ تغییرات در fixture، harness و مستندات هستند.
