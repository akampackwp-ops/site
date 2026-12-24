# سفارش‌های ChatGPT ماژول سئو

این فایل نقطه شروع سفارش‌های سئو در این پوشه است. پیش از هر تحلیل، راهنمای کامل سفارش را بخوان:

- `docs-cms/website-development/php-managed-website/order-chatgpt/README.md` — قرارداد مرکزی سفارش‌ها، وضعیت و تحویل.
- `docs-cms/website-development/php-managed-website/order-chatgpt/seo/README.md` — دامنه تحلیل، قواعد یافته‌ها و عملیات مجاز.
- `akampack/modules/seo/order.schema.json` و `delivery.schema.json` — قرارداد دقیق ورودی و خروجی.

## داده‌های سفارش

داده واقعی در `orders/<order_id>.json` و بسته `seo_package` قرار دارد. بسته شامل متن و ساختار واقعی محتوا، تیترها، تصاویر، لینک‌ها، inventory مقصدهای داخلی تأییدشده، شواهد بررسی لینک خارجی و اطلاعات نسخه/هش منبع است. هیچ‌یک از این داده‌ها را از روی حدس تکمیل نکن.

مرجع برند در ریشه سفارش و `task.brand_reference` معرفی شده است. ابتدا مسیر دقیق `brand_reference.entrypoint` را از سفارش جاری بخوان و فقط برای بررسی ادعاهای مرتبط، اسناد مجاز و مرتبط برند را باز کن. داده برند جایگزین متن صفحه یا شواهد فنی SEO نیست.

## پردازش و تحویل

- سفارش: `orders/<order_id>.json`
- وضعیت: `status/<order_id>.json`
- تحویل: `deliveries/<order_id>.json`

شناسه‌ها، `source_sha256`، `source_metadata_sha256` و `package_sha256` را بدون تغییر نگه دار. برای هر item، یافته‌های مستند و `content_operations` ساختاریافته برگردان؛ عملیات بدنه باید دقیق، مبتنی بر مسیر و مقدار قبلی باشد. فقط عملیات مجاز schema را پیشنهاد بده و سطح اطمینان را واقعی اعلام کن. مقصد لینک داخلی باید عیناً در `site_inventory` موجود باشد. متن کامل محتوا را جایگزین نکن.

فایل تحویل را با همان `order_id` در مسیر مورد انتظار ثبت کن. `queue_status=completed` را خودت ننویس؛ CMS پس از اعتبارسنجی و import موفق، سفارش را تکمیل می‌کند. اگر نسخه منبع، داده یا شاهد کافی نیست، `needs_revision` ثبت کن و محدودیت را دقیق توضیح بده.

فایل‌های `SEO_70_STAGE_IMPLEMENTATION.md` و `SEO_NEXT_30_STAGES.md` سوابق فنی/برنامه توسعه‌اند و جای قرارداد جاری سفارش و schemaها را نمی‌گیرند.
