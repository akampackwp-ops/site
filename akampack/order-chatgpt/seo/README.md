# سفارش‌های سئو

از قرارداد عمومی `../README.md` پیروی کن.

- سفارش‌ها: `orders/<order_id>.json`
- وضعیت پردازش: `status/<order_id>.json`
- تحویل: `deliveries/<order_id>.json`

قرارداد ورودی و خروجی در `akampack/modules/seo/order.schema.json` و `delivery.schema.json` تعریف شده است. هر سفارش شامل بخشی از بسته `kaveh-seo-package` با schema نسخه ۲ است. فقط فیلدهای `seo.title`، `seo.description` و `seo.keyword` را تکمیل یا اصلاح کن. شناسه محتوا، نوع محتوا، slug، عنوان، وضعیت، `source_sha256`، `source_metadata_sha256` و `content_context` باید بدون تغییر بمانند. `source_metadata_sha256` اثرانگشت عنوان، نامک، خلاصه و سه فیلد فعلی SEO است؛ آن را بازتولید یا تغییر نده. ادعای فنی، ظرفیت، گواهی، آدرس یا ویژگی‌ای که در متن منبع نیست نساز.

فایل تحویل باید شامل `schema_version=1`، `module=seo`، `order_id` دقیق، `package_type=delivery`، `delivery_type=seo_package`، `status=ready`، `source_package_sha256` برابر `package_sha256` سفارش و `seo_package` با همان قالب و schema نسخه ۲ باشد.

سایت پیش از نوشتن، source hash و hash مستقل metadata فعلی هر محتوا را دوباره بررسی می‌کند و فقط metadata سئو را به‌روزرسانی می‌کند؛ بدنه محتوا هرگز جایگزین نمی‌شود.
