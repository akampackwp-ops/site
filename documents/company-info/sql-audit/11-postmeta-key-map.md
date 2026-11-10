# نقشه کلیدهای postmeta در SQL تاریخی

**منبع:** فایل `website-development/sql/h280103_new.sql`، blob SHA `16a921782ee67c1b4d029b0bce2f9ceb417bdc2f`.

این پرونده فقط نام کلیدها، تعداد تکرار و ساختار عمومی متادیتا را ثبت می‌کند؛ مقادیر حساس کاربران، سفارش‌ها، فرم‌ها، پرداخت و credential استخراج یا منتشر نمی‌شوند.

## شمارش بازبینی‌شده

- `won_postmeta`: **4,453 ردیف**.
- کلیدهای متمایز: **216**.
- `meta_id`ها یکتا هستند و هیچ تکراری در این 4,453 ردیف مشاهده نشد.
- تمام `post_id`های متادیتا به یک رکورد موجود در `won_posts` اشاره می‌کنند؛ orphan در این اتصال مشاهده نشد.

## کلیدهای شاخص و تعداد

| کلید | تعداد |
|---|---:|
| `_wp_attached_file` | 133 |
| `_wp_attachment_metadata` | 133 |
| `_wp_page_template` | 127 |
| `_elementor_edit_mode` | 112 |
| `_elementor_data` | 107 |
| `_woodmart_main_layout` | 51 |
| `_woodmart_whb_header` | 50 |
| `_thumbnail_id` | 45 |
| `_woodmart_product_design` | 30 |
| `_woodmart_single_product_style` | 30 |
| `_menu_item_type` | 15 |
| `_menu_item_object` | 15 |
| `_menu_item_object_id` | 15 |
| `_menu_item_url` | 15 |
| `_product_attributes` | 9 |
| `_product_image_gallery` | 2 |
| `_elementor_page_settings` | 3 |

علاوه بر این‌ها، 27 نام کلید در خانواده `_woodmart_*` و 13 نام در خانواده `_elementor*` دیده شده است. کلیدهای CSS، عنوان صفحه، هدر، سایدبار، منو و تنظیمات محصول نیز وجود دارند.

## بررسی امن Elementor

- 107 ردیف `_elementor_data` به این نوع رکوردها متصل‌اند: 83 revision، پنج page منتشرشده، ده `cms_block` منتشرشده، دو `elementor_library` منتشرشده، یک page در trash، یک post در trash و پنج product در trash.
- 100 مقدار از 107 مقدار با JSON parser مستقیم قابل خواندن بودند؛ هفت مقدار به‌دلیل خطای escape در JSON به‌صورت قابل اعتماد parse نشدند. آن هفت مقدار دست‌کاری یا بازنویسی نشده‌اند.
- در ساختارهای parse‌شده، widgetهایی از نوع متن، تصویر، گالری، اسلایدر، عنوان، منو، محصولات و اجزای Woodmart دیده شدند.
- 63 شناسه attachment متمایز در ارجاع‌های تصویری قابل تطبیق با رکوردهای attachment پیدا شد. این فقط وجود ارجاع در metadata را نشان می‌دهد، نه وجود فایل فیزیکی روی هاست.

## خانواده‌های ساخت و نمایش محتوا

- Elementor: `_elementor_data`، `_elementor_edit_mode`، `_elementor_version`، `_elementor_template_type`، `_elementor_page_assets`، `_elementor_page_settings` و `_elementor_controls_usage`.
- Woodmart: کلیدهای `_woodmart_*` برای header، layout، sidebar، title، product design، tab و تنظیمات نمایش.
- Visual Composer/WPBakery: `_wpb_vc_js_status` و کلیدهای CSS سفارشی.
- منوها: خانواده `_menu_item_*` برای نوع آیتم، والد، مقصد، URL، کلاس، آیکون و رفتار نمایش.
- رسانه: `_wp_attached_file`، `_wp_attachment_metadata` و `_thumbnail_id`.
- تنظیمات صفحه: `_wp_page_template` و فیلدهای CSS/asset اختصاصی قالب.

## خانواده‌های فروشگاهی و مرز داده حساس

کلیدهای محصولی مانند `_price`، `_regular_price`، `_sale_price`، `_stock_status`، `_product_attributes` و `_product_image_gallery` در snapshot وجود دارند. این‌ها فقط مدل تاریخی WooCommerce را نشان می‌دهند و کاتالوگ جاری آکام‌پک نیستند.

در dump کلیدهای مرتبط با سفارش، مشتری، پرداخت، نشانی، تماس و نشست نیز وجود دارند. مقدارهای این گروه‌ها بررسی محتوایی یا ثبت نشده‌اند. اعداد قدیمی 4,333 و 4,453 متعارض نیستند: بازشماری کامل و قابل تکرار همین blob، 4,453 ردیف را تأیید کرد و عدد 4,333 کنار گذاشته می‌شود.
