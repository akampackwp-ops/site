# گزارش مراحل ۱۶۱۶ و ۱۶۱۷ — جهت، چرخش صفحه و دسترس‌پذیری فرم

## مرحله ۱۶۱۶: تغییر جهت و چرخش viewport
- تغییر جهت سند بین RTL و LTR در مرورگر و بررسی مقدار computed direction.
- بررسی نبود سرریز افقی در هر دو جهت.
- تغییر viewport از portrait با ابعاد 390×844 به landscape با ابعاد 844×390 و بررسی ابعاد و سرریز.
- آزمون در Chromium از طریق Playwright؛ شبیه‌سازی viewport است و آزمون دستگاه فیزیکی نیست.
- CI: https://github.com/akampackwp-ops/site/actions/runs/44926082521
- نتیجه: completed / success.

## مرحله ۱۶۱۷: ارتباط label، hint و error در فرم
- افزودن fixture فرم مستقل به آزمون مرورگری.
- بررسی اتصال label به ورودی نام و ایمیل از طریق `labels`.
- بررسی resolve شدن شناسه‌های `aria-describedby` برای راهنما و خطا.
- بررسی وضعیت `aria-invalid` برای ایمیل نامعتبر.
- بررسی اعتبارسنجی بومی مرورگر برای فیلد required و قالب email.
- بررسی حرکت فوکوس صفحه‌کلید از فیلد نام به ایمیل.
- CI: https://github.com/akampackwp-ops/site/actions/runs/44926225416
- نتیجه: completed / success.

## محدوده و محدودیت
این نتایج مربوط به اجرای خودکار Chromium در CI هستند. آزمون روی دستگاه واقعی، مرورگرهای دیگر یا صفحه‌خوان واقعی انجام نشده است.


## مرحله ۱۶۱۸: رفتار ارسال فرم و اعتبارسنجی بومی
- حذف `novalidate` از fixture آزمایشی تا رفتار واقعی constraint validation مرورگر سنجیده شود.
- ارسال فرم نامعتبر با `requestSubmit()`؛ بررسی جلوگیری از رویداد submit، وقوع رویداد invalid و انتقال فوکوس به نخستین فیلد نامعتبر.
- تکمیل ورودی‌ها با نام و ایمیل معتبر و بررسی dispatch شدن رویداد submit.
- جلوگیری از navigation در listener آزمون؛ هیچ داده‌ای ارسال نمی‌شود.
- CI: https://github.com/akampackwp-ops/site/actions/runs/44926400401
- نتیجه: completed / success.

## محدوده
این مرحله اعتبارسنجی بومی Chromium را می‌سنجد؛ جایگزین آزمون با صفحه‌خوان، مرورگرهای دیگر یا دستگاه واقعی نیست.


## مرحله ۱۶۱۹: کنتراست پیام‌های خطای فرم
- بررسی رنگ متن خطا در سطح روشن.
- بررسی رنگ متن خطا در سطح تیره و پابرگ.
- بررسی رنگ حاشیه فیلد دارای `aria-invalid="true"` در سطح تیره.
- آزمون computed style در Chromium؛ نتیجه با رنگ‌های تعریف‌شده در هسته مشترک تطبیق داده شد.
- CI: https://github.com/akampackwp-ops/site/actions/runs/44926548179
- نتیجه: completed / success.
