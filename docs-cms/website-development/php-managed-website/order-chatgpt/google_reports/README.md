# سفارش‌های گزارش گوگل

این ماژول از قرارداد عمومی `../README.md` پیروی می‌کند.

- سفارش: `orders/<request_id>.json`
- وضعیت: `status/<request_id>.json`
- تحویل: `deliveries/<request_id>.json`

راهنمای کامل تحلیل، فیلدها و قواعد GA4 و Search Console در `docs-cms/website-development/php-managed-website/modules/google_reports/CHATGPT_WORKFLOW.md` است؛ لحن و ساختار تحلیل مدیریتی نیز در `docs-cms/website-development/php-managed-website/modules/google_reports/AI-ANALYSIS-GUIDE.md` تعریف شده است. قرارداد فنی سفارش و تحویل در `akampack/modules/google_reports/analysis-request.schema.json` و `delivery.schema.json` قرار دارد. مسیرهای واقعی همین فایل‌ها در دستور هر سفارش به ChatGPT معرفی می‌شوند.

شناسه `order_id` با `request_id` برابر است. فایل تحویل باید `module=google_reports`، `package_type=analysis_delivery` و `request_id` یکسان داشته باشد. خروجی فقط زمانی کامل است که schema تحویل گزارش گوگل را پاس کند.
