# تطبیق شمار رکوردها بر اساس نوع محتوا و وضعیت

**منبع:** `website-development/sql/h280103_new.sql`، blob SHA `16a921782ee67c1b4d029b0bce2f9ceb417bdc2f`  
**روش:** شمارش مجدد رکوردهای `won_posts` بر اساس نوع و وضعیت؛ فقط شمارش تجمیعی.

| نوع محتوا | وضعیت | تعداد |
|---|---|---:|
| page | publish | 11 |
| page | trash | 6 |
| post | trash | 9 |
| post | auto-draft | 1 |
| attachment | inherit | 133 |
| shop_order | wc-processing | 34 |
| product | trash | 30 |
| product_variation | trash | 3 |
| portfolio | trash | 9 |
| nav_menu_item | publish / draft | 14 / 1 |
| cms_block | publish | 10 |
| revision | inherit | 146 |

سایر انواع منتشرشده ثبت‌شده در dump شامل mc4wp-form، wpcf7_contact_form، woodmart_sidebar، woodmart_slide، woodmart_size_guide، elementor_library، custom_css، wp_global_styles و elementor_font هستند؛ این‌ها صفحه یا نوشته عادی وبلاگ نیستند.

## کنترل جمع
جمع انواع محتوا در جدول `won_posts` برابر ۴۱۸ رکورد است. تعداد وضعیت‌ها نیز با جمع ۴۱۸ رکورد سازگار است.

## مرز محرمانگی
برای سفارش‌ها فقط شمارش ۳۴ رکورد حفظ شده است. هیچ شناسه سفارش، مبلغ، مشتری، آدرس، ایمیل یا جزئیات تراکنش استخراج نشده است.