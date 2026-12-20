# یافته‌های taxonomy و کاتالوگ آزمایشی در SQL

**منبع:** `website-development/sql/h280103_new.sql`، blob SHA `16a921782ee67c1b4d029b0bce2f9ceb417bdc2f`.

## شمارش و taxonomyهای شناسایی‌شده

- `won_terms`: 33 ردیف.
- `won_term_taxonomy`: 33 ردیف.
- `won_term_relationships`: 103 رابطه.
- 10 taxonomy متمایز: `category`، `product_cat`، `product_type`، `product_visibility`، `nav_menu`، `pa_brand`، `pa_color`، `woodmart_slider`، `elementor_library_type` و `wp_theme`.

## رابطه واقعی termها با محتوا

| Taxonomy / term | رابطه واقعی | مقصدهای مشاهده‌شده |
|---|---:|---|
| `category` / دسته‌بندی نشده | 9 | نه post در trash |
| `product_cat` / مد و لباس | 30 | سی product در trash |
| `product_type` / simple | 29 | بیست‌ونه product در trash |
| `product_type` / variable | 1 | یک product در trash |
| `nav_menu` / فهرست اصلی | 8 | هشت nav_menu_item منتشرشده |
| `nav_menu` / Categories | 1 | یک nav_menu_item منتشرشده |
| `nav_menu` / منو موبایل | 5 | پنج nav_menu_item منتشرشده |
| `woodmart_slider` / Best sellers | 2 | دو woodmart_slide منتشرشده |
| `elementor_library_type` / header | 1 | یک elementor_library منتشرشده |
| `wp_theme` / woodmart | 1 | یک wp_global_styles منتشرشده |

در taxonomyهای `pa_brand` نه برند عمومی نامرتبط با بسته‌بندی و در `pa_color` سه رنگ دیده می‌شود. رابطه‌های برند به productهای trash متصل‌اند. سه رابطه رنگ به object_idهایی اشاره می‌کنند که در `won_posts` پیدا نشدند؛ بنابراین به‌عنوان رابطه orphan ثبت می‌شوند و نباید بازسازی شوند.

## نشانه‌های محتوای demo

در terms تاریخی، دسته «مد و لباس»، برندهایی مانند Alessi، Eva Solo، Flos، Hay، Joseph Joseph، KLÖBER، Louis Poulsen، Magisso و Vitra و رنگ‌هایی مانند کرم، مشکی و قهوه‌ای دیده می‌شوند. این مجموعه با سبد محصولات بسته‌بندی آکام‌پک هم‌خوانی ندارد و داده آزمایشی/باقی‌مانده فروشگاه قالبی است؛ نه دسته‌بندی یا برندهای شرکت.

در post type محصول نیز 30 رکورد تاریخی وجود دارد که همگی در وضعیت trash هستند. هیچ term یا slug تاریخی نباید بدون بررسی و تأیید مالک به ساختار CMS جدید منتقل شود.

## نکته درباره ستون count

مقدار ذخیره‌شده در `term_taxonomy.count` در چند مورد با تعداد رابطه‌های خام برابر نیست؛ این اختلاف به‌ویژه برای termهایی دیده می‌شود که رابطه‌شان به post یا product در وضعیت trash وصل است. برای تحلیل باید هم رابطه خام و هم نوع/وضعیت مقصد بررسی شود؛ عدد ذخیره‌شده به‌تنهایی معیار صحت یا تعداد محتوای منتشرشده نیست.

این ممیزی فقط snapshot تاریخی را توصیف می‌کند. تطبیق taxonomyهای جاری باید با sitemap و export امن دیتابیس زنده انجام شود؛ چنین exportی هنوز دریافت نشده است.
