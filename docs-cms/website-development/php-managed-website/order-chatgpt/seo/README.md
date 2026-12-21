# سفارش‌های سئو

از قرارداد عمومی `../README.md` پیروی کن.

- سفارش‌ها: `orders/<order_id>.json`
- وضعیت پردازش: `status/<order_id>.json`
- تحویل: `deliveries/<order_id>.json`

قرارداد ورودی و خروجی در `akampack/modules/seo/order.schema.json` و `delivery.schema.json` تعریف شده است. هر سفارش شامل بخشی از بسته `kaveh-seo-package` با schema نسخه ۲ است. سه فیلد `seo.title`، `seo.description` و `seo.keyword` را تکمیل یا اصلاح کن و برای هر محتوا `findings` و `content_operations` ساختاریافته برگردان. بسته شامل متن واقعی محتوا، تیترها، تصاویر، لینک‌ها، فهرست URLهای داخلی تأییدشده و شواهد بررسی لینک خارجی است؛ از همین شواهد برای پیشنهادهای مشخص استفاده کن. شناسه محتوا، نوع محتوا، slug، عنوان، وضعیت، `source_sha256`، `source_metadata_sha256` و `content_context` باید بدون تغییر بمانند. `source_metadata_sha256` اثرانگشت عنوان، نامک، خلاصه و سه فیلد فعلی SEO است؛ آن را بازتولید یا تغییر نده. ادعای فنی، ظرفیت، گواهی، آدرس یا ویژگی‌ای که در متن منبع نیست نساز.

فایل تحویل باید شامل `schema_version=1`، `module=seo`، `order_id` دقیق، `package_type=delivery`، `delivery_type=seo_package`، `status=ready`، `source_package_sha256` برابر `package_sha256` سفارش و `seo_package` با همان قالب و schema نسخه ۲ باشد.

سایت پیش از نوشتن metadata، source hash و hash مستقل metadata فعلی هر محتوا را دوباره بررسی می‌کند. عملیات بدنه در `content_operations` باید مسیر دقیق، مقدار قبلی، مقدار پیشنهادی، دلیل و confidence داشته باشند:
- `replace_internal_link`: مقصد باید دقیقاً در `site_inventory` باشد؛ فقط confidence حداقل ۰٫۹۸ می‌تواند پس از تطبیق نسخه و مقدار قبلی به‌صورت خودکار اعمال شود.
- `set_alt`، `propose_text_revision` و `propose_external_link`: پیشنهاد هستند و برای اعمال به تأیید مدیر نیاز دارند.
بدنه محتوا هرگز با متن کامل تحویل جایگزین نمی‌شود؛ فقط عملیات ساختاریافته و معتبر روی نسخه دقیق منبع اعمال می‌شوند. یافته‌ها در گزارش مستقل سئو ذخیره می‌شوند.
