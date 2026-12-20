# ممیزی نام گزینه‌ها و جدول‌های بدون INSERT

منبع: blob فایل `website-development/sql/h280103_new.sql` با SHA `16a921782ee67c1b4d029b0bce2f9ceb417bdc2f`. این بررسی فقط نام optionها و ساختار جدول‌ها را ثبت می‌کند؛ مقدارها عمداً استخراج یا نمایش داده نمی‌شوند.

## جدول options
- تعداد ردیف‌های INSERT در `won_options`: 665.
- نام optionهای متمایز در این گذر: 665.
- خانواده‌های قابل مشاهده: تنظیمات پایه WordPress، Elementor/Elementor Pro، Woodmart و XTS، WooCommerce، Slider Revolution، WPBakery، Duplicator، Jetpack، Mailchimp for WordPress، Contact Form 7، Akismet و widgetها.
- گزینه‌های کلیدی شناسایی‌شده در سطح نام: `siteurl`، `home`، `blogname`، `blogdescription`، `template`، `stylesheet`، `active_plugins`، `permalink_structure`، `show_on_front`، `page_on_front`، `page_for_posts` و `WPLANG`.

## هشدار امنیتی
نام گزینه‌هایی مرتبط با ایمیل مدیر، تنظیمات mailserver، secretها، کلید اتصال و لایسنس افزونه‌ها در جدول وجود دارند. مقدار هیچ‌یک در این پرونده ثبت نمی‌شود. فایل SQL خام باید همچنان backup حساس تلقی شود و دسترسی به آن محدود بماند.

## جدول‌های تعریف‌شده بدون INSERT
شمارش کلی جدول‌های CREATE/INSERT در [14-sql-count-reconciliation.md](14-sql-count-reconciliation.md) ثبت شده است. فهرست زیر همان جدول‌های تعریف‌شده بدون INSERT را با هدف بررسی دامنه داده نگه می‌دارد:

- `won_actionscheduler_claims`
- `won_duplicator_packages`
- `won_e_events`
- `won_e_notes`
- `won_e_notes_users_relations`
- `won_e_submissions`
- `won_e_submissions_actions_log`
- `won_e_submissions_values`
- `won_links`
- `won_revslider_layer_animations`
- `won_revslider_layer_animations_bkp`
- `won_revslider_navigations`
- `won_revslider_navigations_bkp`
- `won_revslider_sliders_bkp`
- `won_revslider_slides_bkp`
- `won_revslider_static_slides_bkp`
- `won_wc_download_log`
- `won_wc_order_addresses`
- `won_wc_order_coupon_lookup`
- `won_wc_order_operational_data`
- `won_wc_order_tax_lookup`
- `won_wc_product_attributes_lookup`
- `won_wc_rate_limits`
- `won_wc_reserved_stock`
- `won_wc_webhooks`
- `won_woocommerce_api_keys`
- `won_woocommerce_downloadable_product_permissions`
- `won_woocommerce_log`
- `won_woocommerce_payment_tokenmeta`
- `won_woocommerce_payment_tokens`
- `won_woocommerce_shipping_zones`
- `won_woocommerce_shipping_zone_locations`
- `won_woocommerce_shipping_zone_methods`
- `won_woocommerce_tax_rates`
- `won_woocommerce_tax_rate_locations`

نبود INSERT در این dump فقط یعنی داده‌ای برای آن جدول در همین فایل صادر نشده است؛ نه اینکه قابلیت مربوطه هرگز فعال نبوده یا در دیتابیس فعلی وجود ندارد.

## نتیجه
این یافته‌ها تکمیل‌کننده inventory ساختار دیتابیس هستند. برای بازسازی CMS جدید نباید صرف وجود option یا جدول را نیازمندی قطعی فرض کرد. لازم است نیاز جاری مالک، سایت زنده و export امن دیتابیس جاری مبنای تصمیم باشد.


## افزونه‌ها و قالب ثبت‌شده

بررسی نام گزینه‌های ساختاری `active_plugins` و گزینه‌های قالب نشان می‌دهد قالب ثبت‌شده `woodmart` است و فهرست افزونه‌های snapshot شامل AbzarWP Woodmart، Akismet، Prime Slider Lite، Contact Form 7، Duplicator، Elementor Pro، Elementor، Mailchimp for WordPress، WooCommerce و Woodmart Core است. مسیر Duplicator در آرایه دوبار تکرار شده است؛ این تکرار به‌تنهایی نصب دو نسخه مستقل را اثبات نمی‌کند.

این فهرست فقط snapshot تاریخی را توصیف می‌کند و فعال بودن فعلی افزونه‌ها در سایت زنده را ثابت نمی‌کند. مقادیر حساس optionها، license keyها، mail settings و secretها استخراج نشده‌اند.
