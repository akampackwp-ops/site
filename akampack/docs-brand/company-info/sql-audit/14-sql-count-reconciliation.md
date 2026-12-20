# دفتر اعتبارسنجی شمارش SQL

**منبع:** `website-development/sql/h280103_new.sql`، blob SHA `16a921782ee67c1b4d029b0bce2f9ceb417bdc2f`.

## شمارش بازخوانی و تأییدشده

| موجودیت | شمارش |
|---|---:|
| جدول‌های CREATE شده | 69 |
| جدول‌های دارای INSERT | 34 |
| جدول‌های تعریف‌شده بدون INSERT | 35 |
| `won_posts` | 418 |
| `won_postmeta` | 4,453 |
| کلیدهای متمایز postmeta | 216 |
| `won_options` | 665 |
| `won_terms` | 33 |
| `won_term_taxonomy` | 33 |
| `won_term_relationships` | 103 |
| attachment | 133 |
| page publish | 11 |
| page trash | 6 |
| post trash | 9 |
| post auto-draft | 1 |
| product trash | 30 |
| product_variation trash | 3 |
| portfolio trash | 9 |
| revision | 146 |
| shop_order با وضعیت wc-processing | 34 |

## روش اعتبارسنجی

- blob با SHA فوق مستقیماً از مخزن دریافت شد؛ طول محتوای متنی SQL برابر 9,461,660 نویسه است.
- parser مرز رشته‌های نقل‌قول‌شده، escapeهای MySQL، پرانتزهای tuple و پایان INSERT را رعایت کرد.
- هر 418 tuple جدول posts با 23 ستون INSERT و هر 4,453 tuple جدول postmeta با چهار ستون سازگار بود.
- شناسه‌های اصلی post و meta_id یکتا بودند؛ تمام post_idهای postmeta به یک post موجود اشاره داشتند.
- شمارش attachment از post_type در همان جدول posts استخراج شد.
- taxonomy و رابطه‌ها با join میان terms، term_taxonomy، term_relationships و posts بازشماری شدند.

## اصلاح اعداد قدیمی

اعداد پایین‌تر 385/4,333/110/7 که در نسخه قبلی برخی اسناد آمده بودند، با بازخوانی کامل و مستقیم blob فعلی تأیید نشدند و کنار گذاشته شدند. اعداد جدول بالا مبنای جاری این snapshot هستند.

## محدودیت

این اعتبارسنجی، شمارش و تحلیل ساختاری dump است؛ restore کامل MySQL و مقایسه با دیتابیس زنده انجام نشده است. هیچ مقدار حساس از options، کاربران، سفارش‌ها، آدرس‌ها، ایمیل‌ها، IP، user-agent، فرم‌ها، نشست‌ها، tokenها یا credentialها استخراج یا منتشر نشده است.
