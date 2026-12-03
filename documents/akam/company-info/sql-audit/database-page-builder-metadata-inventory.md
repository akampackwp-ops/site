# شواهد صفحه‌ساز و قالب در صفحات منتشرشده snapshot

**منبع:** `website-development/sql/h280103_new.sql`، جدول `won_postmeta`؛ فقط نام کلیدها و شمار تکرار در ۱۱ صفحه منتشرشده بررسی شده است.

## کلیدهای متداول مشاهده‌شده
- `_elementor_data`: در ۵ صفحه منتشرشده
- `_elementor_edit_mode`: در ۵ صفحه
- `_elementor_template_type`: در ۵ صفحه
- `_elementor_version`: در ۵ صفحه
- `_elementor_controls_usage`: در ۴ صفحه
- `_woodmart_main_layout`: در ۹ صفحه
- `_wp_page_template`: در ۸ صفحه
- `wd_page_css_files`: در ۷ صفحه
- کلیدهای CSS و تنظیمات عنوان/هدر Woodmart نیز در چند صفحه دیده شده‌اند.

## نتیجه
ظاهر صفحات در snapshot صرفاً از ستون `post_content` ساخته نشده و به metadata صفحه‌ساز Elementor و قالب Woodmart وابسته است. انتقال متن به‌تنهایی برای بازسازی بصری کافی نیست.

## حفاظت
مقادیر خام `_elementor_data` و سایر metadata کپی نشده‌اند؛ این سند فقط نام کلیدها و شمارش تجمیعی را ثبت می‌کند.