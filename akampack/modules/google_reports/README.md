# گزارش و تحلیل گوگل

ماژول مستقل GA4 و Google Search Console برای CMS کاوه. تمام PHP، CSS، JavaScript، قراردادهای JSON و Worker داخل همین پوشه نگهداری می‌شوند؛ هیچ کد اختصاصی به فایل‌های عمومی CMS منتقل نمی‌شود.

## معماری

- اتصال OAuth گوگل با scopeهای فقط‌خواندنی Analytics و Search Console؛ توکن‌ها و Client Secret با AES-256-GCM در فضای خصوصی ماژول نگهداری می‌شوند.
- انتخاب جداگانه Property برای GA4 و Search Console.
- جمع‌آوری گزارش‌های خام GA4 و Search Console در بازه پیش‌فرض ۶۰ روز کامل تا روز گذشته.
- ذخیره snapshotها در JSON خصوصی.
- ساخت بسته تحلیل و ارسال آن به مخزن GitHub:
  - سفارش‌ها: `.kaveh/orders/google_reports/`
  - تحویل تحلیل: `.kaveh/deliveries/google_reports/`
- دریافت تحویل‌ها با دکمه «دریافت تحلیل‌های آماده» و نگهداری تاریخچه در JSON خصوصی.
- هیچ اتصال OpenAI API وجود ندارد. ChatGPT فایل سفارش را می‌خواند و خروجی مطابق `delivery.schema.json` می‌سازد.

## گردش‌کار ChatGPT

راهنمای دقیق بررسی سفارش‌ها و قالب تحویل در فایل `CHATGPT_WORKFLOW.md` قرار دارد.

## ساختار بسته

درخواست شامل `request_id`، سایت، بازه، داده‌های GA4 و Search Console و قرارداد تحلیل است. هیچ access token، refresh token، Client Secret یا GitHub token وارد بسته نمی‌شود.

نام فایل تحویل باید دقیقاً با `request_id` یکی باشد و در مسیر تحویل قرار بگیرد. نمونه ساختار:

```json
{
  "schema_version": 1,
  "module": "google_reports",
  "package_type": "analysis_delivery",
  "request_id": "gr-YYYYMMDD-HHMMSS-random",
  "created_at": "ISO-8601",
  "site": {},
  "period": {},
  "analysis": {
    "overview": "خلاصه مدیریتی مبتنی بر داده",
    "findings": [],
    "actions": []
  },
  "evidence": [],
  "actions": []
}
```

هر تحلیل باید فقط از داده‌های بسته استفاده کند؛ داده ناقص، ردیف‌های محدودشده، بازه گزارش و تفاوت شاخص‌ها باید صریح باشند. برای مقدار ناموجود مقدار صفر نسازید.

## زمان‌بندی

تنظیم فاصله ۱ تا ۹۰ روز، تاریخ شروع و منطقه زمانی در پنل موجود است. Cron سرور باید Worker را هر ۵ دقیقه اجرا کند:

```cron
*/5 * * * * /usr/bin/php /absolute/path/akampack/modules/google_reports/worker.php
```

مسیر PHP و نصب را با سرور واقعی جایگزین کنید. Worker فقط داده را جمع‌آوری و بسته را در GitHub ثبت می‌کند؛ ChatGPT باید جداگانه سفارش را بررسی و فایل تحویل را ایجاد کند. دریافت تحلیل از پنل دستی است.

## راه‌اندازی

1. ماژول را در مدیریت ماژول‌ها نصب و فعال کنید.
2. در Google Cloud، OAuth Client از نوع Web application بسازید و APIهای Google Analytics Data API، Google Analytics Admin API و Search Console API را فعال کنید.
3. Redirect URI نشان‌داده‌شده در پنل را عیناً در OAuth Client ثبت کنید.
4. Client ID و Secret را ذخیره و حساب گوگل را متصل کنید.
5. فهرست Propertyها را دریافت و GA4 و/یا Search Console را انتخاب کنید.
6. مخزن GitHub و توکن دارای دسترسی Contents برای نوشتن سفارش‌ها و خواندن تحویل‌ها را تنظیم کنید.
7. برای اجرای دوره‌ای Cron را نصب کنید.

## محدودیت‌های نسخه زیرساخت

- اتصال OAuth و خواندن داده‌ها باید با حساب واقعی و تنظیمات Google Cloud همان سایت آزمایش شود.
- گزارش‌های GA4 و GSC جداگانه‌اند؛ اگر یکی در دسترس نباشد، snapshot وضعیت خطای همان سرویس را نگه می‌دارد و سرویس دیگر می‌تواند داده معتبر ارائه کند.
- این نسخه هنوز داشبوردهای تحلیلی پیشرفته، مقایسه بازه‌ها، گزارش‌های سفارشی و مدیریت بازخورد تحلیل را پیاده نمی‌کند؛ زیرساخت تبادل و آرشیو آماده توسعه مرحله‌ای است.
- ماژول به نصب یا Cron دسترسی ندارد؛ این کار پس از استقرار روی سرور انجام می‌شود.
