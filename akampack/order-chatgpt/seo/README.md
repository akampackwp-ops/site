# سفارش‌های سئو

از قرارداد عمومی `../README.md` پیروی کن.

- سفارش‌ها: `orders/<order_id>.json`
- وضعیت پردازش: `status/<order_id>.json`
- تحویل: `deliveries/<order_id>.json`

قرارداد ورودی و خروجی در `akampack/modules/seo/order.schema.json` و `delivery.schema.json` تعریف شده است. هر سفارش شامل بخشی از بسته `kaveh-seo-package` است. فقط فیلدهای `seo.title`، `seo.description` و `seo.keyword` را تکمیل یا اصلاح کن. شناسه محتوا، نوع محتوا، slug، عنوان، وضعیت، `source_sha256` و `content_context` باید بدون تغییر بمانند. ادعای فنی، ظرفیت، گواهی، آدرس یا ویژگی‌ای که در متن منبع نیست نساز.

فایل تحویل باید شامل `schema_version=1`، `module=seo`، `order_id` دقیق، `package_type=delivery`، `delivery_type=seo_package`، `status=ready`، `source_package_sha256` برابر `package_sha256` سفارش و `seo_package` با همان قالب و schema باشد.

سایت پیش از نوشتن، source hash و مشخصات فعلی هر محتوا را دوباره بررسی می‌کند و فقط metadata سئو را به‌روزرسانی می‌کند؛ بدنه محتوا هرگز جایگزین نمی‌شود.
