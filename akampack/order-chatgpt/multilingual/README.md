# سفارش‌های ChatGPT ماژول چندزبانه

این فایل نقطه شروع سفارش‌های ترجمه در این پوشه است. پیش از ترجمه، منابع زیر را بخوان:

- `docs-cms/website-development/php-managed-website/order-chatgpt/README.md` — قرارداد مرکزی سفارش‌ها و وضعیت.
- `docs-cms/website-development/php-managed-website/order-chatgpt/multilingual/README.md` — قرارداد بسته ترجمه و تحویل.
- `docs-cms/website-development/php-managed-website/modules/multilingual/README.md` — معماری و چرخه ترجمه سایت.
- `akampack/modules/multilingual/order.schema.json` و `delivery.schema.json` — schemaهای دقیق.
- `website-development/MULTILINGUAL.md` را نسبت به `brand_reference.folder` باز کن؛ این فایل مرجع قواعد زبان و ترجمه نصب جاری است، اگر موجود باشد.

## داده‌های سفارش

ورودی واقعی فقط bundle موجود در `orders/<order_id>.json` است. هر سفارش ممکن است یک بخش از bundle بزرگ‌تر باشد؛ آن را مستقل پردازش کن و chunkهای مختلف را ادغام نکن. زبان مقصد در هر package ثابت است. ترجمه باید همه segmentهای موجود را پوشش دهد، بدون حذف یا افزودن محتوا.
هر `content_package.source` باید `seo_title`، `seo_description` و `seo_keyword` غیرخالی داشته باشد؛ مقدار whitespace-only، حتی اگر از فاصله نشکن یا فاصله Unicode دیگری تشکیل شده باشد، غیرخالی محسوب نمی‌شود. سفارش ترجمه پیش از تکمیل این سه فیلد نباید ساخته شود؛ اگر بسته‌ای برخلاف schema این شرط را ندارد، آن را ترجمه یا تکمیل حدسی نکن و با `needs_revision` گزارش بده. مقادیر SEO مبدأ را عیناً حفظ کن و فقط فیلدهای مقصدی را ترجمه کن که در `metadata_segments` آمده‌اند.

مرجع برند در ریشه سفارش و `task.brand_reference` معرفی شده است. ابتدا مسیر دقیق `brand_reference.entrypoint` را از سفارش جاری بخوان؛ سپس برای نام رسمی شرکت و محصولات، واژه‌نامه و لحن، فقط اسناد مرتبط را باز کن. حفظ معنای ادعاهای فنی و ثبات نام‌گذاری الزامی است.

## شناسه‌ها و تحویل

- سفارش: `orders/<order_id>.json`
- وضعیت: `status/<order_id>.json`
- تحویل: `deliveries/<order_id>.json`

شناسه‌ها، مسیرها، متن مبدأ، source hashها و metadata hashها را عیناً حفظ کن. ترجمه کامل فقط در فیلدهای ترجمه‌شده قرار می‌گیرد؛ هیچ شناسه یا فیلد ساختاری را ترجمه نکن. فایل تحویل باید دقیقاً با schema و hash bundle سفارش منطبق باشد. اگر یک segment یا داده لازم در دسترس نیست، سفارش را ready اعلام نکن و `needs_revision` با توضیح دقیق ثبت کن.
