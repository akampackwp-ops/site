# قرارداد اتصال ماژول به سفارش‌های ChatGPT

برای اتصال هر ماژول، فایل `modules/<module_slug>/order-chatgpt.php` بسازید و تابع `cms_order_chatgpt_import_<module_slug>()` را پیاده کنید.

الگوی مفهومی:

```php
function cms_order_chatgpt_import_example(): array
{
    $sync = cms_order_chatgpt_sync_module('example');
    $imported = [];
    $ignored = $sync['ignored'] ?? [];

    foreach ($sync['deliveries'] ?? [] as $orderId) {
        // 1) Read with cms_order_chatgpt_local_delivery('example', $orderId).
        // 2) Validate the complete module-specific schema and order identity.
        // 3) Import the result into this module's private storage.
        // 4) Only after successful import:
        cms_order_chatgpt_mark_completed('example', $orderId);
        $imported[] = $orderId;
    }

    return ['imported' => $imported, 'ignored' => $ignored, 'statuses' => $sync['statuses'] ?? []];
}
```

این نمونه شبه‌کد است؛ هر ماژول باید خطاها، schema، idempotency و آرشیو اختصاصی خودش را کامل پیاده کند. تابع نباید به قالب عمومی سایت وابسته شود. سرویس مرکزی فقط انتقال امن سفارش و تحویل را انجام می‌دهد؛ تفسیر و واردکردن خروجی مسئولیت adapter ماژول است.

## زمینه برند خودکار

ماژول‌ها نباید مسیر یا نام برند را hardcode کنند. سرویس مرکزی هنگام ساخت سفارش، مرجع `akampack/docs-brand/README.md` را در `brand_reference` بسته و `task.brand_reference` درج می‌کند. این رفتار برای سفارش مستقیم و صف محلی یکسان است؛ adapterهای جدید نیز بدون کد اختصاصی این زمینه را دریافت می‌کنند. عامل ChatGPT باید دستورالعمل پوشه برند را رعایت کند و در نبود اطلاعات معتبر، به‌جای حدس‌زدن وضعیت نیازمند بازبینی ثبت کند.
