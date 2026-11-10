# تنظیم صفحه خانه و وبلاگ در تنظیمات snapshot SQL

**منبع:** `website-development/sql/h280103_new.sql`، جدول `won_options`؛ فقط کلیدهای عمومی منتخب بررسی شده‌اند.

## مقادیر عمومی ثبت‌شده
- `show_on_front`: مقدار `page`؛ یعنی صفحه ایستا به‌عنوان خانه تنظیم شده است.
- `page_on_front`: شناسه ۲۸۹۷؛ در `won_posts` رکوردی با عنوان «صفحه اصلی» و slug `homepage` وجود دارد.
- `page_for_posts`: شناسه ۳۷۸؛ در `won_posts` صفحه «وبلاگ» با slug `blog` وجود دارد.
- `permalink_structure`: `/%postname%/`.
- `siteurl` و `home`: هر دو به `http://new.akampack.com` اشاره می‌کنند.

## نتیجه و محدودیت
تنظیمات بالا فقط وضعیت همان snapshot را توصیف می‌کنند. به دلیل اشاره به دامنه `new.akampack.com`، این مقادیر نباید به تنظیمات جاری سایت `akampack.com` تعمیم داده شوند. برای URLهای فعلی، HTML و sitemap زنده مرجع‌اند.