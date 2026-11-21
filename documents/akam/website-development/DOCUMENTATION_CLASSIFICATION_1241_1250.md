# نرمال‌سازی فاصله‌های aria-controls تک‌هدفه — مراحل ۱۲۴۱ تا ۱۲۵۰

## ده مرحله

1. کد تولیدی دریافت مقصد یکتا در `theme/js/mother.js` بررسی شد.
2. مشخص شد مقدار خام `aria-controls` بدون tokenization در Map جست‌وجو می‌شد.
3. این رفتار برای مقدار تک‌هدفه با فاصله‌های ابتدا/انتها، tab یا newline شکست می‌خورد.
4. تابع دریافت مقصد به tokenization با ASCII whitespace تغییر کرد.
5. تابع فقط دقیقاً یک شناسهٔ غیرخالی را می‌پذیرد؛ چند شناسه به‌صورت ضمنی به یکی تبدیل نمی‌شوند.
6. fixture منوی دوم در HTML با فاصله، tab و newline پیرامون شناسه به‌روزرسانی شد.
7. assertion مستقل برای آماده‌شدن toggle و panel اضافه شد.
8. آزمون‌های قبلی استقلال منوها، مقصد ناموجود و شناسهٔ تکراری حفظ شدند.
9. چک‌لیست و سند معماری و نمایه‌های مستندات به‌روزرسانی شدند.
10. همه فایل‌های تغییرکرده پس از commit دوباره دریافت و محتوای تغییرات بررسی شد.

## فایل‌های تغییرکرده

- `theme/js/mother.js`
- `theme/tests/mother-browser-test.html`
- `theme/tests/mother-browser-test.js`
- `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md`
- `documents/akam/website-development/MOTHER_CSS_JS_ARCHITECTURE.md`

## محدودیت

بررسی ایستا و تأیید commitها انجام شد. مرورگر واقعی و CI در این نوبت اجرا نشده‌اند.

11. fixture و assertion منفی برای رد مقدار چندشناسه‌ای در قرارداد تک‌پنلی اضافه شد.
