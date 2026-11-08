# نقشه کلیدهای postmeta در SQL تاریخی

این پرونده فقط نام کلیدها و نقش ساختاری آن‌ها را مستند می‌کند؛ مقدارهای meta استخراج یا منتشر نمی‌شوند.

## خانواده‌های مرتبط با ساخت و نمایش محتوا
- Elementor: `_elementor_data`، `_elementor_edit_mode`، `_elementor_version`، `_elementor_template_type`، `_elementor_page_assets`، `_elementor_page_settings`، `_elementor_controls_usage`.
- Woodmart: کلیدهای `_woodmart_*` برای header، layout، sidebar، title، product design، tab و تنظیمات نمایش.
- Visual Composer/WPBakery: `_wpb_vc_js_status` و کلیدهای CSS سفارشی.
- منوها: خانواده `_menu_item_*` برای نوع آیتم، والد، مقصد، URL، کلاس، آیکون و رفتار نمایش.
- رسانه: `_wp_attached_file`، `_wp_attachment_metadata` و `_thumbnail_id`.
- تنظیمات صفحه: `_wp_page_template` و فیلدهای CSS/asset اختصاصی قالب.

## خانواده‌های فروشگاهی
کلیدهای محصولی مانند `_price`، `_regular_price`، `_sale_price`، `_stock_status`، `_product_attributes`، `_product_image_gallery` و `_thumbnail_id` در snapshot وجود دارند. وجود آن‌ها فقط مدل تاریخی WooCommerce را نشان می‌دهد؛ نه کاتالوگ جاری آکام‌پک.

## مرز داده حساس
در dump کلیدهای مرتبط با سفارش، مشتری، پرداخت، نشانی، تماس و نشست نیز وجود دارند. هیچ مقدار یا نمونه واقعی از این گروه‌ها در این سند ثبت نمی‌شود. نام‌کلیدها برای شناسایی سطح ریسک ذکر شده‌اند، نه برای استخراج داده.

## تعارض شمارش
در اسناد قبلی بازشماری 4,333 ردیف postmeta ثبت شده، در حالی که یک گذر مستقل روی INSERTهای همین blob عدد 4,453 را به دست داده است. اختلاف 120 ردیفی هنوز با روش مستقل سوم و مقایسه رکوردبه‌رکورد حل نشده است. بنابراین هیچ‌یک از دو عدد به‌عنوان شمارش قطعی نهایی اعلام نمی‌شود.
