# ممیزی ساختار Slider Revolution در SQL

منبع: جدول‌های `won_revslider_*` در snapshot تاریخی.

## موجودی
- 7 رکورد slider.
- 20 رکورد slide.
- 7 رکورد static slide.
- 109 رکورد CSS.
- 47 رکورد CSS backup.
- جدول‌های backup برای slider، slide، static slide، navigation و animation نیز در schema تعریف شده‌اند؛ همه آن‌ها الزاماً داده INSERT ندارند.

## عنوان‌ها و aliasهای ثبت‌شده
- `main-slider`
- `Best seller` با alias `best_seller`
- `black-friday`
- `black-friday1`
- `black-friday2`
- `black-friday3`
- `black-friday4`

## تفسیر
نام‌های Best seller و black-friday همراه با سایر بقایای فروشگاه Woodmart نشان می‌دهند این اسلایدرها به احتمال زیاد متعلق به نسخه فروشگاهی/دموی تاریخی‌اند. این‌ها نباید بدون بررسی بصری و تطبیق با سایت رسمی به CMS جدید منتقل شوند.

## قواعد بازیابی
- تنظیمات slider در ستون‌های ساختاری مانند params و settings و لایه‌های هر slide ذخیره می‌شوند؛ صرف انتقال post_content کافی نیست.
- بازیابی دقیق به فایل‌های uploads و ارجاع‌های رسانه‌ای، CSS، ترتیب slide و تنظیمات قالب نیاز دارد.
- مقدار خام params/layers و CSS در این پرونده بازنشر نشده است.
- فایل‌های SVG/رسانه و CSS قدیمی قبل از استفاده باید از نظر امنیت و سازگاری بررسی شوند.

## نتیجه برای طراحی سایت جدید
Slider Revolution یک وابستگی تاریخی در snapshot است، نه الزام معماری CMS آینده. اگر در طراحی جدید اسلایدر لازم باشد، باید ابتدا نمونه‌های واقعی سایت رسمی و نیاز مالک مشخص شوند.
