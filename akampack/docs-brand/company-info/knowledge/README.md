# راهنمای بانک دانش آکام‌پک

این پوشه مجموعه پرونده‌های موضوعی است؛ لازم نیست همه اسناد برای هر درخواست خوانده شوند. برای پیدا کردن سند مناسب از [نمایه موضوعی](./INDEX.md) استفاده کن.

## مسیر سریع
- هویت، تاریخچه، مدیران و ظرفیت: [company-core](./company-core/README.md)
- مشخصات و کاربرد محصولات: [products](./products/README.md)
- ادعاهای منتشرشده و تفاوت نسخه‌های فارسی/انگلیسی/عربی: [site-content-audit](./site-content-audit/README.md)
- موضوع‌های تولید، مواد اولیه، کیفیت، فروش، مشتری و عملیات: نمایه موضوعی بالا.

## ترتیب اعتبار
پرونده دارای سند و تأیید صریح بر خلاصه بدون منبع مقدم است. متن وب‌سایت یا SQL تاریخی فقط نشان‌دهنده وضعیت همان منبع در زمان ثبت است. ادعاهای فنی و تجاری قبل از انتشار باید با مسئول مربوط تأیید شوند.

## جلوگیری از تکرار
- برای هر واقعیت، یک پرونده مرجع انتخاب کن؛ در فایل‌های دیگر به آن لینک بده، نه اینکه همان متن را دوباره کپی کنی.
- اطلاعات اختصاصی محصول در products/ و اطلاعات هویت/شرکت در company-core/ مرجع هستند.
- site-content-audit/ و website-pages/ فقط شواهد محتوای منتشرشده را نگه می‌دارند.


## تفکیک پرونده‌های هم‌موضوع

شباهت عنوان به معنی تکرار کامل نیست. برای انتخاب سند مرجع، دامنه‌ها را این‌گونه تفکیک کن:

- `claim-evidence-register.md`: وضعیت و شکاف هر ادعا؛ `claim-source-traceability.md`: مسیر رسیدن از ادعا به منبع؛ `company-fact-evidence-and-claim-verification-register.md`: قالب ثبت واقعیت و شواهد جدید. برای یک ادعای واحد، رکورد مرجع را فقط یک‌بار نگه دار.
- `production-order-traveler-and-batch-record-content.md`: فهرست فیلدهای پرونده بچ؛ `production-order-traveler-and-routing-control.md`: کنترل مسیر ساخت، نسخه دستور و اجرای تولید.
- `product-regulatory-and-customer-compliance-matrix.md`: انطباق SKU با نیاز مشتری و کاربرد؛ `regulatory-market-access-and-product-compliance-matrix.md`: الزامات ورود/عرضه در بازار مقصد.
- `customer-master-data-and-account-governance.md`: کیفیت و تغییر اطلاعات حساب مشتری؛ `data-quality-and-master-data-governance.md`: حاکمیت داده مرجع در همه دامنه‌ها.
- `product-specification-template.md`: شناسنامه پایه مشخصات محصول؛ `product-specification-change-control-template.md`: ارزیابی و تصویب تغییر نسبت به نسخه پایه.
- `waste-management-and-authorized-disposal.md`: اصول و جریان‌های پسماند؛ `waste-segregation-and-authorized-disposal-control.md`: کنترل اجرایی، تراز جرم و مدارک تحویل.
- پرونده‌های دوزبانه با عنوان مشابه در حوزه ایمنی، مواد شیمیایی، پیمانکار، آب و ماشین‌آلات نسخه‌های مکمل/زبان‌محورند؛ قبل از ساخت سند تازه، هر دو را بررسی و فقط تفاوت‌های واقعی را حفظ کن.

گزارش‌های شمارش و snapshot SQL در `company-info/sql-audit/` هستند و مرجع صحت جاری محصول یا شرکت نیستند.
