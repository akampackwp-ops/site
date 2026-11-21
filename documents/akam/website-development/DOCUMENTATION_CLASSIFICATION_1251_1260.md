# پوشش فاصله‌های aria-controls در سه جزء — مراحل ۱۲۵۱ تا ۱۲۶۰

## ده مرحله بررسی و تکمیل

1. مصرف‌کنندگان تابع مشترک `getUniqueTarget` در منو، disclosure و password toggle مرور شدند.
2. بررسی شد که اصلاح قبلی، قرارداد تک‌هدفه را در هر سه مسیر اعمال می‌کند.
3. fixture منو با فاصله، tab و newline پیرامون شناسه حفظ شد.
4. fixture افشاسازی با newline و tab پیرامون شناسه تنظیم شد.
5. fixture کنترل رمز با form feed و carriage return پیرامون شناسه تنظیم شد.
6. assertion بازشدن disclosure به‌عنوان شاهد اتصال معتبر نگه داشته شد.
7. assertion مستقلی برای پذیرش فاصله‌های پیرامون aria-controls افشاسازی افزوده شد.
8. assertion تغییر نوع ورودی رمز و وضعیت aria-pressed حفظ شد و assertion تشخیصی مستقل به آن افزوده شد.
9. آزمون‌های منفی مقصد چندگانه، ناموجود و تکراری حفظ شدند؛ مستندات و چک‌لیست به‌روز شدند.
10. فایل‌های تغییرکرده پس از commit دوباره دریافت و fixtureها و assertionها بررسی شدند.

## فایل‌های تغییرکرده

- `theme/tests/mother-browser-test.html`
- `theme/tests/mother-browser-test.js`
- `theme/tests/RESPONSIVE-QUALITY-CHECKLIST.md`
- `documents/akam/website-development/MOTHER_CSS_JS_ARCHITECTURE.md`

## محدودیت

این نوبت پوشش تست و مستندات را گسترش داد و کد تولیدی تغییر نکرد. بررسی ایستا انجام شده؛ مرورگر واقعی و CI اجرا نشده‌اند.
