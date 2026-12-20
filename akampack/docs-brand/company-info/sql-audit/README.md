# ممیزی snapshot قدیمی WordPress

تمام گزارش‌های این پوشه فقط به snapshot تاریخی دیتابیس WordPress آکام‌پک مربوط‌اند. این داده‌ها وضعیت دیتابیس زنده فعلی، CMS جدید یا وضعیت کنونی سایت را اثبات نمی‌کنند.

## گزارش‌های مرجع

- [14 — دفتر شمارش و تطبیق SQL](14-sql-count-reconciliation.md): مرجع واحد شمارش جدول‌ها، posts، postmeta، options، taxonomy و attachment.
- [13 — موجودی رسانه](13-media-library-inventory.md): مرجع واحد تعداد، نوع فایل، ارجاع‌های تصویر و شکاف backup فیزیکی.
- [15 — options و جدول‌های بدون INSERT](15-options-and-empty-table-audit.md): نام optionها بدون افشای مقدار و فهرست جدول‌های خالی در dump.
- [16 — نوع محتوا و بقایای demo](16-legacy-content-types-and-demo-remnants.md).
- [17 — ناوبری قدیمی](17-legacy-navigation-audit.md).
- [18 — Slider Revolution](18-slider-revolution-audit.md).
- [19 — postmeta و Elementor](19-postmeta-and-elementor-structure.md): تحلیل اختصاصی Elementor؛ شمارش‌های کلان به گزارش‌های ۱۳ و ۱۴ ارجاع داده می‌شوند.
- [20 — یکپارچگی taxonomy](20-taxonomy-relationship-integrity.md): تمرکز بر اتصال‌ها و رابطه‌های orphan.
- [21 — ارجاع رسانه](21-media-reference-integrity.md): فقط مسیر سازگاری به گزارش مرجع ۱۳؛ داده تکراری در آن نگهداری نمی‌شود.
- [22 — افزونه و قالب فعال در snapshot](22-active-plugin-and-theme-snapshot.md).

## قاعده استفاده

برای بازیابی ساختار و محتوای قدیمی از این گزارش‌ها استفاده کن؛ برای ادعای جاری شرکت، داده‌ها باید با منبع رسمی و تأیید جدید تطبیق داده شوند. شمارش‌های عمومی فقط در گزارش ۱۴ مرجع‌اند و موجودی رسانه فقط در گزارش ۱۳؛ گزارش‌های تخصصی باید به آن‌ها ارجاع دهند، نه اینکه عددهای کلان را دوباره نگهداری کنند.
