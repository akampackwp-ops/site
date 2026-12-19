# Desktop Site Sync

این مستندات مربوط به ابزار دسکتاپ همگام‌سازی سایت است؛ کد منبع فعلی آن در s/desktop-sync/ قرار دارد. مراحل تکمیل‌شده و فایل‌های مرحله‌ای قدیمی حذف شده‌اند؛ وضعیت جاری و موارد باقی‌مانده در همین سند خلاصه شده‌اند.

## قابلیت‌های پیاده‌سازی‌شده در کد
- پروفایل‌های مستقل سایت و تنظیمات خارج از repository.
- ذخیره امن credential با Electron safeStorage و جداسازی Renderer/Main.
- اسکن محلی و ریموت، manifest و SHA-256.
- اتصال SFTP با pin کردن host key و FTPS با اعتبارسنجی TLS؛ FTP ناامن مسدود است.
- مقایسه سه‌طرفه، تشخیص تغییر/حذف/rename و conflict.
- Transfer Plan، تأیید عملیات مخرب، backup، Push/Pull، بررسی hash و rollback فایل.
- تاریخچه عملیات، outbox/inbox رمزگذاری‌شده، SQLite نسخه‌دار و پیش‌نمایش داده فقط‌خواندنی.

## موارد باقی‌مانده
- آزمون واقعی GUI، نصب و safeStorage روی Windows.
- آزمون روی هاست staging واقعی برای SFTP/FTPS، Push/Pull، backup و rollback.
- پیاده‌سازی endpointهای API سمت سایت و اتصال واقعی HTTP.
- فعال‌سازی apply داده فقط پس از تکمیل آزمون‌های conflict، migration و بازیابی.
- امضای کد، updater و بسته‌بندی نهایی Windows.
- ممیزی امنیتی نهایی و پذیرش میدانی.

جزئیات طراحی و کنترل‌ها در ARCHITECTURE.md و SECURITY.md است؛ ترتیب کار در ROADMAP.md.
