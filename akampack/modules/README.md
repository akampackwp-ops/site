# قرارداد ماژول‌های Kaveh

هر ماژول در پوشه‌ای مستقل با شناسه پایدار قرار می‌گیرد. کشف ماژول فقط فایل JSON را می‌خواند و هیچ PHPای را اجرا نمی‌کند.

## ساختار

- `modules/<slug>/module.json`: فراداده ثابت و قابل‌اعتبارسنجی
- `modules/<slug>/module.php`: کد اجرایی و callbackهای چرخه عمر

نمونه manifest:

```json
{
  "slug": "inventory",
  "name": "انبارداری",
  "version": "1.0.0",
  "api": 1,
  "entry": "module.php",
  "routes": ["items.index"],
  "services": ["stock"],
  "permissions": ["inventory.view", "inventory.manage"],
  "tables": ["mod_inventory_items", "mod_inventory_movements"]
}
```

فایل PHP باید آرایه‌ای با کلیدهای `lifecycle`، `routes` و `services` برگرداند. رویدادهای چرخه عمر: `install`، `activate`، `deactivate`، `update` و `uninstall`. callbackها یک آرایه context دریافت می‌کنند که شامل manifest، نسخه قبلی در update و factory اتصال دیتابیس است.

## قواعد

- فقط manifestهای JSON در زمان کشف خوانده می‌شوند.
- فایل PHP فقط برای ماژول نصب‌شده و فعال در زمان اجرا بارگذاری می‌شود؛ برای عملیات lifecycle فقط همان ماژول به‌صورت صریح بارگذاری می‌شود.
- غیرفعال‌سازی هیچ جدول یا داده‌ای را حذف نمی‌کند؛ uninstall عمداً در رابط مدیریتی ارائه نشده است.
- نام route، service و permission در registry با پیشوند slug ثبت می‌شود.
- نام جدول‌ها باید با پیشوند `mod_<slug>_` شروع شوند؛ جداول هسته خارج از مالکیت ماژول هستند.
- callback نصب مسئول ایجاد ساختار اولیه جداول خودش است؛ به‌روزرسانی باید migration افزایشی و بدون حذف داده انجام دهد.
- ماژول نباید قالب یا فایل‌های قالب را تغییر دهد. اتصال UI از طریق نقاط توسعه و قراردادهای هسته انجام می‌شود.


## محدودسازی دسترسی وب‌سرور

در Apache فایل `.htaccess` همین پوشه دسترسی مستقیم HTTP را مسدود می‌کند. در استقرارهای Nginx که `.htaccess` را نمی‌خوانند، این قانون را در server block اضافه کنید:

```nginx
location ^~ /modules/ {
    deny all;
    return 403;
}
```

مسیر URL را متناسب با محل نصب تغییر دهید. فایل‌های PHP ماژول نباید از وب قابل دریافت یا اجرا باشند.
