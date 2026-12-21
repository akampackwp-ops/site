# سفارش‌های ماژول چندزبانه

از قرارداد عمومی `../README.md` پیروی کن. نقطه شروع محلی سفارش‌ها نیز `akampack/order-chatgpt/multilingual/README.md` است؛ این فایل و راهنمای زبان برند را پیش از ترجمه بخوان.

مراجع اختصاصی این سفارش که در `task.instructions` نیز معرفی می‌شوند: راهنمای ماژول چندزبانه در `docs-cms/website-development/php-managed-website/modules/multilingual/README.md`، schemaهای سفارش و تحویل در `akampack/modules/multilingual/` و راهنمای زبان/ترجمه برند در `akampack/docs-brand/website-development/MULTILINGUAL.md`. برای نام‌های رسمی، محصولات، واژه‌نامه و لحن، `akampack/docs-brand/README.md` را ابتدا بخوان و فقط اسناد مرتبط را باز کن. داده قابل ترجمه و ساختار منبع فقط از bundle سفارش می‌آید؛ شناسه‌ها و hashها را دست‌نخورده نگه دار.

- سفارش‌ها: `orders/<order_id>.json`
- وضعیت پردازش: `status/<order_id>.json`
- تحویل: `deliveries/<order_id>.json`

قرارداد ورودی و خروجی در `akampack/modules/multilingual/order.schema.json` و `delivery.schema.json` تعریف شده است. هر سفارش شامل یک بخش مستقل از بسته `kaveh-translation-bundle` با schema نسخه ۲ است. هر `content_package` نیز از قالب `kaveh-translation-package` با schema نسخه ۲ استفاده می‌کند. بسته‌ها برای سازگاری با GitHub Contents API به چند سفارش کوچک تقسیم می‌شوند؛ هر سفارش را مستقل پردازش کن و هرگز بسته‌های مختلف را با هم ادغام یا شناسه‌های آن‌ها را جابه‌جا نکن.

در تحویل، فایل JSON باید شامل این فیلدها باشد:

- `schema_version: 1`
- `module: "multilingual"`
- `order_id`: شناسه دقیق همان سفارش
- `package_type: "delivery"`
- `delivery_type: "multilingual_translation_bundle"`
- `status: "ready"`
- `source_bundle_sha256`: مقدار `bundle_sha256` سفارش، بدون تغییر
- `bundle`: همان ساختار `kaveh-translation-bundle` با ترجمه‌های کامل

مقدار `target.locale` در هر بسته ثابت است. تمام شناسه‌ها، مسیرها، متن مبدأ، `sha256` و `metadata_sha256` باید عیناً حفظ شوند. `metadata_sha256` اثرانگشت مستقل عنوان، نامک، خلاصه و سه فیلد SEO است؛ آن را بازتولید یا تغییر نده. هیچ محتوای تازه‌ای اضافه نکن. سایت کل bundle را با اعتبارسنجی سخت‌گیرانه وارد می‌کند؛ اگر هر مورد ناقص یا قدیمی باشد، سفارش به `needs_revision` برمی‌گردد.
