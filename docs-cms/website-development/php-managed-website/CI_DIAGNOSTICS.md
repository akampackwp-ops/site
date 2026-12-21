# گزارش عیب‌یابی GitHub Actions

تاریخ آخرین بررسی: 2026-12-21

## نتیجه فعلی

جدیدترین اجرای workflow اصلی PHP پس از تغییرات ممیزی، همچنان بدون تخصیص Runner شکست خورده است. metadata اجرا نشان می‌دهد job تکمیل شده اما هیچ step اجرا نشده؛ بنابراین این failure نتیجه lint یا تست‌های PHP نیست و نباید به‌عنوان شکست کد تفسیر شود.

## آخرین اجرای تأییدشده

| Workflow | Run ID | Job ID | نتیجه مشاهده‌شده |
|---|---:|---:|---|
| AkamPack PHP syntax and tests | 50547531086 | 155968993038 | failure؛ runner_id برابر 0؛ runner_name خالی؛ steps خالی |
| AkamPack PHP syntax and tests | 50832187094 | 156882003164 | failure؛ runner_id برابر 0؛ runner_name خالی؛ steps خالی؛ retry قبلی نیز همین وضعیت را داشت |

آخرین اجرای بررسی‌شده در 2026-12-19 ساعت 22:24:16 UTC ثبت شده است. این اجرا روی commit `3f8c3d957b88f1a2b0a1f028124a898780095018` بوده است. اطلاعات Job از GitHub API بازیابی شد؛ هیچ مرحله‌ای از checkout، setup PHP، lint یا test اجرا نشده است. علت دقیق تخصیص‌نیافتن Runner از metadata موجود قابل تعیین نیست.

## تغییرات نگهداری workflow

- lint سراسری PHP فقط در `.github/workflows/akampack-php-lint.yml` اجرا می‌شود.
- workflow اختصاصی `.github/workflows/php-module-check.yml` از lint تکراری پاک‌سازی شده و فقط آزمون‌های هدفمند Google Reports و قرارداد ماژول را اجرا می‌کند.
- این تغییر ساختاری مشکل تخصیص Runner را رفع نمی‌کند؛ اجرای موفق همچنان لازم است.

## اقدام لازم

1. در تنظیمات مخزن خصوصی و حساب GitHub، دسترسی GitHub Actions و امکان تخصیص hosted runner بررسی شود.
2. صفحه run بالا و بخش check details/annotations بررسی شود تا علت دقیق از سمت GitHub مشخص شود.
3. پس از در دسترس بودن Runner، workflow اصلی PHP و workflow ماژول اجرا و log واقعی بررسی شود.
4. فقط خطاهایی که در step واقعی مشاهده می‌شوند اصلاح شوند.

## وضعیت

CI هنوز تأیید نشده است. تا زمانی که Runner تخصیص پیدا نکند و lint/test stepها واقعاً اجرا نشوند، هیچ ادعایی درباره سبز بودن CI یا عبور کامل تست‌ها معتبر نیست.
