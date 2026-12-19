# مستندات CMS و توسعه فنی

این پوشه مرجع مستندات CMS مستقل PHP، معماری عمومی، استانداردهای فنی قابل‌انتقال و تصمیم‌های پیاده‌سازی است. محتوای معرفی شرکت یا اطلاعات اختصاصی آکام‌پک نباید در این پوشه نگهداری شود.

## نمایه کامل

برای فهرست مسیرهای مستنداتی این پوشه، DOCUMENT_INDEX.md را ببین.

## اسناد معماری تکمیلی
- کتابخانه سکشن و صفحه‌ساز: website-development/php-managed-website/architecture/SECTION_LIBRARY_AND_FUTURE_PAGE_BUILDER_PLAN.md
- مشخصات تاریخی چندزبانگی CMS: website-development/php-managed-website/architecture/TRANSLATION_CMS_SPEC.md

## ساختار مالکیت
- معماری و وضعیت CMS: website-development/php-managed-website/README.md
- تصمیم‌های معماری: website-development/php-managed-website/DECISIONS.md
- نقشه راه سطح‌بالا: website-development/php-managed-website/ROADMAP.md
- کارهای باقی‌مانده: website-development/php-managed-website/REMAINING_WORK.md
- نصب و استقرار: website-development/php-managed-website/deployment/
- قرارداد ماژول‌ها: website-development/php-managed-website/modules/
- سفارش‌های مرکزی ChatGPT: website-development/php-managed-website/order-chatgpt/
- استانداردهای عمومی توسعه وب: website-development/
- ترجیحات عمومی همکاری: user-preferences/

## مرزبندی با مستندات آکام‌پک
اطلاعات شرکت، هویت برند، محصولات، ظرفیت‌ها، مشتریان، شواهد، محتوای صفحات، URLهای اختصاصی، تصاویر، دموها و قواعد نگارش سایت آکام‌پک فقط در akampack/docs-akampack/ قرار می‌گیرند. برای تولید مقاله یا محتوای سایت آکام‌پک، مرجع اصلی بانک دانش همان پوشه است؛ مستندات فنی CMS منبع ادعاهای تجاری یا محصولی نیستند.

## قواعد نگهداری
1. هر تصمیم معماری جدید در DECISIONS.md ثبت شود.
2. فقط کارهای اجرا‌نشده یا آزمون‌نشده در REMAINING_WORK.md باقی بمانند.
3. ROADMAP.md ترتیب سطح‌بالای توسعه را نگه می‌دارد، نه فهرست ریز مراحل.
4. گزارش‌های مرحله‌ای قدیمی که کارهای انجام‌شده را تکرار می‌کردند حذف/بازنشسته شدند؛ سوابق تصمیم‌های مؤثر در DECISIONS.md باقی می‌مانند.
5. کد، ابزار و مستندات CMS داخل بسته اجرایی akampack/ قرار نمی‌گیرند؛ به‌جز محتوای مخصوص خود سایت در akampack/docs-akampack/.
