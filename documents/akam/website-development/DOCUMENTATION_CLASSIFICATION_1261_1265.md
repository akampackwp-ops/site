# رد NBSP در aria-controls — مراحل ۱۲۶۱ تا ۱۲۶۵

1. تابع تولیدی `getUniqueTarget` و جداکننده‌های ASCII آن بازبینی شد.
2. مشخص شد helper آزمون NBSP را رد می‌کند، اما fixture مستقلی برای مسیر واقعی اتصال کنترل وجود نداشت.
3. fixture منفی با NBSP بین دو شناسه به HTML آزمون افزوده شد.
4. assertion مستقل اضافه شد تا کنترل با مقدار NBSP آماده‌سازی نشود؛ آزمون چندمقصدی ASCII حفظ شد.
5. چک‌لیست و سند معماری به‌روزرسانی شدند و فایل‌ها پس از commit دوباره دریافت و بررسی شدند.

## فایل‌های تغییرکرده
- `theme/tests/mother-browser-test.html`
- `theme/tests/mother-browser-test.js`
- `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md`
- `documents/akam/website-development/MOTHER_CSS_JS_ARCHITECTURE.md`

## محدودیت
بررسی ایستا انجام شده است. مرورگر واقعی و CI اجرا نشده‌اند؛ بنابراین نتیجهٔ اجرای runtime هنوز تأیید نشده است.
