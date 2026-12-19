# سفارش‌های گزارش گوگل

این ماژول از قرارداد عمومی `../README.md` پیروی می‌کند.

- سفارش: `orders/<request_id>.json`
- وضعیت: `status/<request_id>.json`
- تحویل: `deliveries/<request_id>.json`

راهنمای کامل تحلیل، فیلدها، قواعد GA4 و Search Console و قالب تحویل در فایل `akampack/modules/google_reports/CHATGPT_WORKFLOW.md` و schemaهای همان ماژول است.

شناسه `order_id` با `request_id` برابر است. فایل تحویل باید `module=google_reports`، `package_type=analysis_delivery` و `request_id` یکسان داشته باشد. خروجی فقط زمانی کامل است که schema تحویل گزارش گوگل را پاس کند.
