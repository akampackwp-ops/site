# اطلاعات کامل ساخت سایت و قوانینش

این پوشه مرجع فنی پروژه بازطراحی و ساخت CMS آکام‌پک است.

## نقشه موضوعی
- [ممیزی SQL و دیتابیس تاریخی](../../../knowledge/wordpress-database-audit.md)
- [فهرست محتوای دیتابیس](../../../knowledge/database-content-inventory.md)
- [ساختار عمیق جداول](../../../knowledge/database-structure-deep-dive.md)
- [بررسی گزینه‌های وردپرس](../../../knowledge/database-options-review.md)
- [ممیزی صفحات منتشرشده در SQL](../../../knowledge/database-published-page-content-audit.md)
- [استانداردهای توسعه رابط](../../../DEVELOPMENT_STANDARDS.md)
- [معماری چندزبانه](../../../MULTILINGUAL.md)
- [راهنمای تحویل پروژه](../../../PROJECT_HANDOFF.md)
- [README اصلی پروژه](../../../README.md)

## اصول غیرقابل نقض
1. سایت زنده https://akampack.com/ بدون اجازه صریح مالک تغییر نمی‌کند.
2. SQL موجود یک snapshot تاریخی است که به new.akampack.com اشاره دارد؛ دیتابیس زنده تلقی نمی‌شود.
3. پیش از هر update در GitHub، فایل و SHA تازه دریافت می‌شود.
4. داده خصوصی کاربران، سفارش‌ها، فرم‌ها، نشست‌ها، IPها، tokenها و credentialها وارد مستندات نمی‌شوند.
5. URLهای فعلی، ساختار زبان‌ها، canonical، hreflang و redirectها در مهاجرت باید ممیزی و حفظ شوند.
6. هر قابلیت CMS باید بر اساس نیاز تأییدشده طراحی شود؛ وجود افزونه در SQL قدیمی به معنی الزام بازسازی آن نیست.

## وضعیت بررسی
- SQL تاریخی: ساختار و برخی محتوای عمومی آن ممیزی شده است.
- بخش‌های باقیمانده: تحلیل امن و عمیق postmeta، taxonomy و رسانه‌ها؛ سپس تطبیق با export امن دیتابیس جاری و URLهای سایت رسمی.
- هیچ export زنده‌ای در این مرحله در دسترس این مستندات ثبت نشده است.
## پرونده‌های تکمیلی SQL
- [نقشه کلیدهای postmeta و مرز داده حساس](./11-postmeta-key-map.md)
- [یافته‌های taxonomy و کاتالوگ آزمایشی](./12-taxonomy-and-demo-catalog-findings.md)
- [موجودی اولیه رسانه‌ها](./13-media-library-inventory.md)
- [دفتر حل اختلاف شمارش SQL](./14-sql-count-reconciliation.md)

**وضعیت:** تحلیل مفهومی postmeta، taxonomy و رسانه‌ها پیش رفته است، اما اختلاف شمارش ردیف‌ها هنوز حل نشده؛ بنابراین SQL هنوز برای حذف فایل آماده اعلام نشده است.

- [ممیزی نام گزینه‌ها و جدول‌های بدون INSERT](./15-options-and-empty-table-audit.md)
- [نوع محتوا و بقایای دموی قالب](./16-legacy-content-types-and-demo-remnants.md)

- [ممیزی ساختار منوی قدیمی](./17-legacy-navigation-audit.md)

- [ممیزی Slider Revolution](./18-slider-revolution-audit.md)
