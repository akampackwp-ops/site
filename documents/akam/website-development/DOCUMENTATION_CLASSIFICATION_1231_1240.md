# هم‌خوانی جداکننده‌های IDREF با ASCII whitespace — مراحل ۱۲۳۱ تا ۱۲۴۰

## ده مرحله بررسی و اقدام

1. helper فعلی و آزمون‌های tokenهای IDREF مرور شدند.
2. مشخص شد regex عمومی `\\s` جداکننده‌های یونی‌کد مانند NBSP را نیز می‌شناسد.
3. این رفتار با قواعد جداکننده‌های ASCII در فهرست IDREF سازگار نیست و می‌تواند آزمون مثبت کاذب بسازد.
4. tokenization helper به space، tab، LF، form feed و CR محدود شد.
5. آزمون مثبت form feed و carriage return اضافه شد.
6. آزمون منفی NBSP اضافه شد تا به‌عنوان بخشی از token باقی بماند، نه جداکننده.
7. پوشش فاصله‌ها، تکرار token معتبر، حساسیت حروف، مقصد ناموجود و شناسه تکراری حفظ شد.
8. کد تولیدی `theme/js/mother.js` تغییر نکرد.
9. چک‌لیست، سند معماری و سه نمایه مستندات به‌روزرسانی شدند.
10. فایل‌های تغییرکرده پس از commit دوباره دریافت و محتوای helper و assertionها بررسی شد.

## فایل‌های تغییرکرده

- `theme/tests/mother-browser-test.js`
- `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md`
- `documents/akam/website-development/MOTHER_CSS_JS_ARCHITECTURE.md`

## محدودیت

بررسی ایستا و تأیید محتوای commit انجام شد. مرورگر واقعی و CI در این نوبت اجرا نشده‌اند.
