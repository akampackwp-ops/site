# Akampack CMS

پروژه بازطراحی و توسعه سامانه اختصاصی مدیریت محتوای وب‌سایت آکام‌پک.

## شروع سریع

برای مدل هوش مصنوعی، نقطه ورود واحد و اجباری فقط `AI_START_HERE.md` است. مدل باید ابتدا همان فایل را کامل بخواند و سپس تمام مسیرها و ترتیب مطالعه‌ای را که در آن تعیین شده اجرا کند. پس از آن، `PROJECT_HANDOFF.md` و اسناد مرتبط را از آخرین نسخه شاخه `main` بخواند. `README.md` فقط معرفی سطح‌بالای پروژه برای انسان‌ها و نقشه مکمل منابع است؛ جایگزین راهنمای شروع نیست.

## هدف

ساخت یک CMS اختصاصی مبتنی بر PHP برای مدیریت وب‌سایت شرکتی و معرفی محصولات/خدمات، با امکانات مدیریت مقاله، سئوی فنی، اتصال به سرویس‌های گوگل و API انتشار محتوای خارجی.

## اصل حیاتی مهاجرت

وب‌سایت فعلی وردپرسی `https://akampack.com/` فعال است. تا پیش از تهیه نسخه پشتیبان، استخراج کامل URLها، انتقال محتوا و آزمایش نسخه جدید، هیچ تغییری روی سایت اصلی انجام نمی‌شود.

- URLهای فعلی باید تا حد امکان عیناً حفظ شوند.
- برای URLهای ناگزیرِ تغییرکرده، نگاشت و ریدایرکت دائمی 301 تعریف می‌شود.
- Sitemap جدید باید URLهای معتبر فعلی را منعکس کند.
- حفظ رتبه گوگل تضمین‌شدنی نیست؛ هدف، جلوگیری از خطاهای مهاجرت و حفظ سیگنال‌های موجود است.

## اطلاعات فعلی سایت

- دامنه: https://akampack.com/
- Sitemap index: https://akampack.com/sitemap_index.xml
- نسخه انگلیسی: https://akampack.com/en/
- نسخه عربی: https://akampack.com/ar/
- نقشه مقالات: https://akampack.com/post-sitemap.xml
- نقشه صفحات: https://akampack.com/page-sitemap.xml
- نقشه دسته‌بندی‌ها: https://akampack.com/category-sitemap.xml

این فهرست‌ها از اطلاعاتی ثبت شده‌اند که مالک پروژه در گفتگو ارائه کرده است؛ هنوز تمام URLهای داخل فایل‌ها استخراج و ممیزی نشده‌اند.

## نیازمندی‌های کلیدی

1. مدیریت صفحات، مقالات، دسته‌بندی‌ها، رسانه‌ها و محصولات.
2. حفظ slug و مسیر URLهای وردپرس.
3. فیلدهای SEO شامل title، meta description، canonical، robots و داده‌های ساخت‌یافته.
4. تولید Sitemap XML و robots.txt.
5. مدیریت redirectهای 301 و خطاهای 404.
6. API امن برای ایجاد، ویرایش و زمان‌بندی انتشار محتوا توسط نرم‌افزارهای خارجی.
7. امکان اتصال Google Analytics 4، Google Search Console و Google Tag Manager؛ اتصال‌ها باید با حساب و مجوز واقعی گوگل آزمایش شوند.
8. مستندسازی تصمیم‌ها، تغییرات، محدودیت‌ها و مراحل آزمون.

## روش توسعه و ایمنی

- توسعه و آزمایش در محیط جدا از دامنه اصلی.
- عدم ذخیره رمزها، کلیدهای API یا توکن‌ها در Git.
- استفاده از متغیرهای محیطی و نگهداری امن اسرار.
- تهیه backup پیش از هر مهاجرت یا تغییر زیرساخت.
- هر قابلیت حیاتی پیش از اتکا در محیط عملی آزمایش می‌شود.

## مرحله فعلی پروژه

در حال حاضر اولویت پروژه **شناخت و مستندسازی جامع کسب‌وکار آکام‌پک** است، نه پیاده‌سازی CMS یا تغییر وب‌سایت. پیش از هر طراحی فنی، باید اطلاعات شرکت، پرونده چهار محصول، مواد اولیه، تولید، کیفیت، مشتریان، صادرات، ساختار سازمانی و هویت برند با منبع و وضعیت تأیید ثبت شوند.

- هیچ تغییر یا deployment روی سایت اصلی بدون درخواست و تأیید صریح مالک انجام نشود.
- اسناد بانک دانش، ادعاهای تأییدنشده و پرسش‌های باز را از هم تفکیک می‌کنند.
- وجود سند یا چک‌لیست به معنی دریافت مدرک، برگزاری مصاحبه یا اجرای آزمون نیست.
- شروع طراحی معماری و پیاده‌سازی CMS به تصمیم و درخواست بعدی مالک وابسته است.

## وضعیت آغازین

- [x] مخزن GitHub پروژه معرفی شد.
- [x] دامنه فعلی و Sitemap index شناسایی شدند.
- [ ] استخراج و آرشیو کامل URLها از سه sitemap.
- [ ] بررسی نسخه پشتیبان و روش دسترسی به محتوای وردپرس.
- [ ] تعیین نسخه PHP، پایگاه داده و محدودیت‌های هاست.
- [ ] تدوین معماری و طرح دیتابیس.
- [ ] نمونه‌سازی و آزمون اتصال Google Search Console و Analytics.
- [ ] پیاده‌سازی CMS و آزمون مهاجرت روی محیط staging.

## مستندات

- [راهنمای تحویل و ادامه پروژه](PROJECT_HANDOFF.md) — نقطه شروع اجباری برای هر چت جدید؛ وضعیت پروژه، تصمیم‌ها، بانک دانش، موارد باز و قدم بعدی.

مستندات تکمیلی در فایل‌های جداگانه نگهداری می‌شوند:

- [استانداردهای توسعه رابط کاربری](documents/website-development/DEVELOPMENT_STANDARDS.md) — قوانین ثابت CSS، استفاده مجدد از کلاس‌ها، سرعت، طراحی مدرن و تجربه موبایل.
- [معماری چندزبانه](documents/akam/website-development/MULTILINGUAL.md) — مسیرهای فارسی/انگلیسی/عربی، ترجمه‌ها، تغییر زبان بدون بارگذاری کامل و سئوی چندزبانه.
- [شناخت کسب‌وکار و هویت محتوایی آکام‌پک](documents/akam/company-info/COMPANY_KNOWLEDGE.md) — مرجع گردآوری و تحلیل ویس‌ها، اطلاعات شرکت، محصولات، مخاطبان، مزیت‌ها و محتوای فعلی پیش از طراحی.
- فایل‌های `REQUIREMENTS.md`، `SEO.md`، `DATABASE.md`، `API.md` و `CHANGELOG.md` در مراحل بعدی تکمیل خواهند شد.

## بانک دانش و ممیزی وضع موجود

- [مرجع شناخت شرکت آکام‌پک](documents/akam/company-info/COMPANY_KNOWLEDGE.md) — اطلاعات کسب‌وکار، محصولات، شواهد و اسناد تخصصی.
- [گزارش ممیزی ساختاری دیتابیس وردپرس](documents/akam/company-info/sql-audit/wordpress-database-audit.md) — یافته‌های snapshot تاریخی؛ نه وضعیت قطعی سایت زنده.
- [چک‌لیست تکمیل ممیزی دیتابیس](documents/akam/company-info/sql-audit/database-review-completion-checklist.md) — مرز بررسی انجام‌شده و دروازه‌های باز.
- [درخواست امن اطلاعات از مدیر فنی](documents/akam/company-info/sql-audit/database-safe-evidence-request.md) — قالب حداقل ورودی مجاز برای تطبیق با محیط زنده؛ بدون dump کامل یا داده حساس.

**وضعیت مهم:** ممیزی ساختاری و محتوایی غیرحساس فایل SQL تاریخی در 2026-11-08 تکمیل و در `documents/akam/company-info/sql-audit/` مستند شده است. این نتیجه فقط درباره snapshot تاریخی است؛ ممیزی دیتابیس زنده، تطبیق فایل‌های فیزیکی uploads و تعیین تکلیف امنیت تاریخچه Git جداگانه باقی مانده‌اند.

- [راهنمای نیازسنجی و فروش](documents/akam/company-info/knowledge/sales-guidance.md) — چارچوب عملی پیشنهادی برای نیازسنجی و انتخاب چهار خانواده محصول؛ هنوز دستورالعمل مصوب نیست.
- [پرونده‌های محصولات](documents/akam/company-info/knowledge/products/README.md) — سبد محصولات و وضعیت اطلاعات هر محصول.

## تکمیل‌های عملیاتی بانک دانش

- [بازنگری الزامات اختصاصی مشتری و سفارش](documents/akam/company-info/knowledge/customer-specific-requirements-and-order-review-register.md) — ثبت نیاز مشتری، امکان‌سنجی سفارش، تأیید نمونه و انتقال کنترل‌شده مشخصات به تولید.
- [چارچوب کنترل مستندات و نگهداری سوابق](documents/akam/company-info/knowledge/document-control-and-record-retention-framework.md) — چرخه نسخه‌بندی، تصویب، دسترسی، بازیابی و نگهداری سوابق؛ چارچوب پیشنهادی تا زمان تصویب داخلی.

- [قالب بهای سفارش و بازنگری پیشنهاد قیمت](documents/akam/company-info/knowledge/quotation-costing-and-margin-review-template.md) — تفکیک مواد، زمان ماشین، خدمات، سربار، حمل، حساسیت هزینه و تأیید مالی؛ بدون نرخ یا حاشیه سود ساختگی.

- [الگوی بودجه عملیاتی و پایش انحراف](documents/akam/company-info/knowledge/operational-budget-and-variance-monitoring-template.md) — بودجه/واقعی، انحراف قیمت و مصرف، هزینه واحد و اقدام اصلاحی؛ بدون نرخ یا هدف ساختگی.
- [الگوی پیش‌بینی فروش و برنامه‌ریزی تقاضا](documents/akam/company-info/knowledge/sales-forecast-and-demand-planning-template.md) — تفکیک سفارش قطعی از فرصت و forecast و تبدیل تقاضا به نیاز مواد و ظرفیت.
- [الگوی تحویل به‌موقع و تحلیل تأخیر سفارش](documents/akam/company-info/knowledge/on-time-delivery-and-order-delay-analysis-template.md) — تعریف OTD، ثبت موعد مبنا، طبقه‌بندی علل تأخیر و پیگیری اقدامات.
- [الگوی ممیزی داخلی فرایندها](documents/akam/company-info/knowledge/internal-process-audit-and-action-tracking-template.md) — برنامه ممیزی مبتنی بر ریسک، ثبت شواهد عینی، عدم انطباق و اثربخشی اقدام.

- [پیش‌بینی جریان نقد و سرمایه در گردش](documents/akam/company-info/knowledge/working-capital-and-cash-flow-forecast-template.md) — زمان‌بندی دریافت/پرداخت، سناریوهای نقدینگی و کنترل مطالبات/موجودی/بدهی؛ بدون داده مالی محرمانه.
- [تحلیل بازده تولید و بهره‌وری مواد](documents/akam/company-info/knowledge/production-yield-and-material-efficiency-analysis-template.md) — تراز جرمی، بازده محصول سالم، مصرف ویژه و تحلیل علل ضایعات.
- [کنترل اعتبار مشتری و وصول مطالبات](documents/akam/company-info/knowledge/customer-credit-and-collections-control-template.md) — ارزیابی ریسک اعتباری، دفتر سررسید و گردش پیگیری با رعایت محرمانگی و اختیارات مصوب.
- [پایش مصرف انرژی و هزینه تأسیسات](documents/akam/company-info/knowledge/energy-consumption-and-utility-cost-monitoring-template.md) — قرائت کنتورها، مصرف ویژه، تخصیص شفاف و تحلیل انحراف انرژی.

- [ماتریس آموزش، شایستگی و مجوز انجام کار](documents/akam/company-info/knowledge/training-competency-and-authorization-matrix.md) — ثبت آموزش، ارزیابی عملی و محدوده مجاز فعالیت؛ بدون ادعای صلاحیت واقعی کارکنان.
- [چارچوب ایمنی و گزارش حادثه/شبه‌حادثه](documents/akam/company-info/knowledge/workplace-safety-and-incident-reporting-template.md) — ثبت خطر، مهار فوری، تحلیل علل و پیگیری کنترل‌ها؛ جایگزین ارزیابی تخصصی یا رویه قانونی نیست.
- [دفتر رضایت مشتری و صدای مشتری](documents/akam/company-info/knowledge/customer-satisfaction-and-voice-of-customer-register.md) — ثبت بازخورد، سنجش شفاف، تحلیل موضوعات و پیگیری بهبود با رعایت محرمانگی.
- [راهنمای آمادگی فراخوان و اقدام در بازار](documents/akam/company-info/knowledge/product-recall-and-field-action-playbook.md) — ردیابی دامنه، مهار، ارزیابی تصمیم، اطلاع‌رسانی و اثربخشی؛ چارچوب پیشنهادی.

- [کنترل ضایعات، پسماند و بازیافت](documents/akam/company-info/knowledge/waste-environmental-and-recycling-control-template.md) — شناسایی جریان‌ها، ثبت مقدار و مقصد، تفکیک و کنترل تحویل؛ بدون ادعای مجوز یا عملکرد واقعی.
- [چارچوب امنیت اطلاعات و کنترل دسترسی](documents/website-development/knowledge/information-security-and-access-control-framework.md) — طبقه‌بندی داده، حداقل دسترسی، حفاظت اسرار، پشتیبان و مدیریت رخداد.
- [دفتر الزامات قانونی، مقرراتی و قراردادی](documents/akam/company-info/knowledge/legal-regulatory-and-contractual-obligations-register.md) — ثبت منبع رسمی، دامنه کاربرد، مالک پایش، مدرک انطباق و شکاف‌ها.
- [الگوی مرجوعی و لجستیک معکوس](documents/akam/company-info/knowledge/returns-reverse-logistics-and-disposition-template.md) — دریافت و قرنطینه برگشتی، بررسی فنی، تعیین تکلیف و اتصال به شکایت/بچ.

- [راهنمای سرمایه‌گذاری تجهیزات و CAPEX](documents/akam/company-info/knowledge/capital-expenditure-and-equipment-investment-playbook.md) — ارزیابی گزینه‌ها، هزینه کل مالکیت، تصویب، پذیرش و ارزیابی پس از نصب.
- [کنترل تغییر مشتری و تأیید محصول](documents/akam/company-info/knowledge/customer-change-control-and-product-approval-workflow.md) — ثبت تغییر، ارزیابی اثر، نمونه‌سازی، تأیید مشتری و آزادسازی نسخه.
- [مدیریت قیف فروش B2B](documents/akam/company-info/knowledge/b2b-sales-pipeline-and-opportunity-management.md) — مراحل فرصت، نیازسنجی محصولات، پیش‌بینی و انتقال کامل سفارش به عملیات.

- [دفتر ریسک بازار و تجاری](documents/akam/company-info/knowledge/market-and-commercial-risk-register.md) — ثبت ریسک‌های مشتری، بازار، ارز، مواد، وصول، تأمین و صادرات.
- [پرونده احراز توانمندی چاپ و لمینت](documents/akam/company-info/knowledge/packaging-printing-and-lamination-capability-qualification.md) — تبدیل اشاره کلی به قابلیت چاپ/لمینت به ماتریس قابل اثبات فنی و تولیدی.
- [پرونده ورود به بازار صادراتی](documents/akam/company-info/knowledge/export-market-entry-and-country-dossier-template.md) — ارزیابی تقاضا، تعرفه، مقررات، لجستیک، طرف تجاری و اقتصاد معامله به تفکیک کشور.

- [برنامه توسعه حساب مشتریان کلیدی و مدیریت رابطه B2B](documents/akam/company-info/knowledge/key-account-and-customer-development-plan.md) — شناسنامه حساب، نقشه ذی‌نفعان، کشف نیاز چهار خانواده محصول، بازنگری رابطه و شاخص‌های پیشنهادی؛ چارچوب پیشنهادی و نه توصیف فرایند جاری.

- [راهنمای پذیرش مشتری جدید و آمادگی نخستین سفارش](documents/akam/company-info/knowledge/customer-onboarding-and-first-order-readiness-playbook.md) — دروازه‌های ثبت، نیازسنجی، امکان‌سنجی، نمونه، پیشنهاد، انتقال به تولید و مرور پس از تحویل؛ چارچوب پیشنهادی.

- [قالب برنامه‌ریزی و گزارش بازدید مشتری و جلسه فنی](documents/akam/company-info/knowledge/customer-visit-and-technical-meeting-report-template.md) — دستور جلسه، چک‌لیست مشاهده خطوط بسته‌بندی، تفکیک شواهد از فرضیه، ثبت نمونه و اقدام‌ها؛ قالب پیشنهادی.

- [راهنمای ارتباط با مشتری در شکایت و بازیابی خدمت](documents/akam/company-info/knowledge/customer-complaint-communication-and-service-recovery-playbook.md) — تأیید دریافت، طبقه‌بندی، مهار، ارتباط مرحله‌ای، گزینه‌های بازیابی و بستن پرونده؛ چارچوب پیشنهادی.

## بسته تکمیلی فروش، مشتری و عملیات — 2026-11-07

- [سیاست نمونه محصول و گردش تأیید مشتری](documents/akam/company-info/knowledge/sample-policy-and-approval-workflow.md) — ثبت، هزینه، آماده‌سازی، ارزیابی و تأیید نمونه؛ چارچوب پیشنهادی.
- [راهنمای بازبینی قرارداد B2B و ثبت تعهدات](documents/akam/company-info/knowledge/b2b-contract-review-and-obligation-register.md) — کنترل بندها، تعهدات، تصویب، تمدید و انقضا؛ نیازمند تطبیق حقوقی.
- [کنترل قیمت‌گذاری، تخفیف و استثناهای تجاری](documents/akam/company-info/knowledge/commercial-discount-and-pricing-exception-control.md) — مبانی هزینه، اختیار تخفیف، استثنا و پایش حاشیه؛ بدون فرض نرخ یا اختیار جاری.
- [چارچوب هماهنگی فروش، عملیات و برنامه‌ریزی تولید (S&OP)](documents/akam/company-info/knowledge/sales-production-operations-planning-sop.md) — چرخه پیشنهادی تقاضا، ظرفیت، مواد، مالی و تصمیم‌های برنامه‌ریزی.
- [چارچوب SLA خدمات مشتری و ارجاع](documents/akam/company-info/knowledge/customer-service-sla-and-escalation-framework.md) — طبقه‌بندی درخواست، مالکیت، زمان پاسخ و ارجاع؛ زمان‌ها نیازمند تصویب.
- [برنامه حفظ مشتری و مدیریت ریسک ریزش](documents/akam/company-info/knowledge/customer-retention-and-churn-risk-plan.md) — نشانه‌های ریسک، برنامه حفظ و شاخص‌های پیشنهادی.
- [چارچوب هوشمندی بازار و پایش رقبا](documents/akam/company-info/knowledge/market-intelligence-and-competitor-monitoring.md) — منابع عمومی، دفتر شواهد، قواعد مقایسه و گزارش بازار.
- [دروازه‌های معرفی محصول و تجاری‌سازی](documents/akam/company-info/knowledge/product-launch-and-commercialization-gate.md) — فرصت، تعریف، امکان‌سنجی، نمونه، آمادگی عرضه و بازبینی.
- [گردش کار محتوا، سرنخ و تحویل به فروش](documents/akam/company-info/knowledge/marketing-content-and-lead-handoff-workflow.md) — کنترل ادعا، ثبت سرنخ، تحویل و سنجش تبدیل.
- [قالب جلسه کسب‌وکار و دفتر تصمیم](documents/akam/company-info/knowledge/business-meeting-and-decision-log.md) — دستور جلسه، ثبت تصمیم، مالک اقدام و پیگیری.

## بسته تکمیلی کنترل سفارش، تولید، انبار و گزارش — 2026-11-07

- [کنترل اصلاح و لغو سفارش مشتری](documents/akam/company-info/knowledge/customer-order-amendment-and-cancellation-control.md) — ارزیابی اثر بر تولید، مواد، مالی، قرارداد و نسخه سفارش.
- [حاکمیت اطلاعات پایه مشتری و حساب](documents/akam/company-info/knowledge/customer-master-data-and-account-governance.md) — ایجاد/تغییر حساب، کنترل داده حساس، دسترسی و کیفیت داده.
- [کنترل طرح چاپ، فایل گرافیکی و تأیید نمونه چاپ](documents/akam/company-info/knowledge/packaging-artwork-and-print-approval-control.md) — نسخه فایل، پیش‌ازچاپ، تأیید مشتری و جلوگیری از مصرف طرح منسوخ.
- [کنترل آماده‌سازی ارسال، بارگیری و اثبات تحویل](documents/akam/company-info/knowledge/dispatch-loading-and-proof-of-delivery-control.md) — تطبیق سفارش، آزادسازی، بارگیری، اسناد و مدرک تحویل.
- [شمارش ادواری انبار و تطبیق موجودی](documents/akam/company-info/knowledge/warehouse-cycle-count-and-stock-reconciliation.md) — شمارش مستقل، تحلیل اختلاف و تصویب تعدیل موجودی.
- [مدیریت موجودی کم‌گردش، راکد و منسوخ](documents/akam/company-info/knowledge/slow-moving-and-obsolete-inventory-management.md) — شناسایی، تعیین تکلیف و کنترل اقلام مشتری‌محور.
- [کنترل دستور تولید، مسیر ساخت و برگه همراه بچ](documents/akam/company-info/knowledge/production-order-traveler-and-routing-control.md) — نسخه مشخصات، مسیر، مواد، ثبت اجرا و آزادسازی.
- [تثبیت برنامه تولید و کنترل تغییرات برنامه](documents/akam/company-info/knowledge/production-schedule-freeze-and-change-control.md) — نسخه برنامه، افق تثبیت و ارزیابی اثر تغییرات.
- [آزادسازی محصول نهایی و کنترل برچسب مشتری](documents/akam/company-info/knowledge/finished-goods-release-and-customer-specific-label-control.md) — وضعیت کیفیت، برچسب نسخه‌دار و انتقال به ارسال.
- [فرهنگ‌نامه KPI و حاکمیت گزارش مدیریتی](documents/akam/company-info/knowledge/business-kpi-dictionary-and-reporting-governance.md) — تعریف، منبع، مالک، کنترل کیفیت داده و نسخه شاخص‌ها.

## بسته تکمیلی مواد، فرایند، کیفیت و ظرفیت — 2026-11-07

- [بازرسی ورودی مواد اولیه و قرنطینه](documents/akam/company-info/knowledge/raw-material-incoming-inspection-and-quarantine.md) — کنترل رسید، نمونه‌برداری، وضعیت‌گذاری و تعیین تکلیف مواد.
- [کنترل جایگزینی مواد اولیه و تأیید مواد جایگزین](documents/akam/company-info/knowledge/material-substitution-and-alternative-approval.md) — ارزیابی فنی، تولیدی، کیفیتی و تجاری پیش از تغییر ماده.
- [کنترل پنجره پارامتر فرایند و دستور ساخت](documents/akam/company-info/knowledge/process-parameter-window-and-recipe-control.md) — دستور نسخه‌دار، ثبت مقدار واقعی و واکنش به انحراف.
- [ثبت تجهیزات اندازه‌گیری، کالیبراسیون و صحه‌گذاری](documents/akam/company-info/knowledge/measurement-equipment-calibration-and-verification-register.md) — شناسنامه ابزار، برنامه کالیبراسیون و ارزیابی اثر نتایج نامعتبر.
- [نظافت، تعویض محصول و پاک‌سازی خط پیش از شروع](documents/akam/company-info/knowledge/production-cleaning-changeover-and-line-clearance.md) — جلوگیری از اختلاط مواد، رنگ، طرح و سفارش.
- [تفکیک ضایعات تولید و تطبیق مصرف مواد](documents/akam/company-info/knowledge/production-scrap-segregation-and-material-reconciliation.md) — طبقه‌بندی، تراز مواد و ضوابط بازگشت به فرایند.
- [نگهداری نمونه شاهد و کتابخانه نمونه مرجع](documents/akam/company-info/knowledge/production-sample-retention-and-reference-library.md) — شناسه‌گذاری، نگهداری، برداشت و پایان دوره نمونه.
- [انتقال الزامات کیفیت به سفارش خرید تأمین‌کننده](documents/akam/company-info/knowledge/supplier-purchase-order-quality-flowdown.md) — مشخصات نسخه‌دار، مدارک، قابلیت ردیابی و اعلام تغییر.
- [آمادگی برای ممیزی و ارزیابی تأمین‌کننده توسط مشتری](documents/akam/company-info/knowledge/customer-audit-and-qualification-visit-readiness.md) — آماده‌سازی شواهد، پاسخ‌گویی و پیگیری یافته‌ها.
- [اعتبارسنجی ظرفیت تولید و تحلیل گلوگاه](documents/akam/company-info/knowledge/production-capacity-validation-and-bottleneck-study.md) — تفکیک ظرفیت اسمی، عملیاتی و قابل تعهد بر پایه داده.

## Additional operational governance documents

- `documents/akam/company-info/knowledge/safety-incident-and-near-miss-management.md` — incident and near-miss reporting, investigation, and corrective action.
- `documents/akam/company-info/knowledge/contractor-management-and-site-access.md` — contractor qualification, induction, supervision, and closeout.
- `documents/akam/company-info/knowledge/permit-to-work-and-energy-isolation-loto.md` — hazardous-work permits and lockout/tagout framework.
- `documents/akam/company-info/knowledge/machinery-risk-assessment-and-guarding-register.md` — machinery hazard assessment and safeguarding register.
- `documents/akam/company-info/knowledge/emergency-response-fire-and-evacuation-plan.md` — emergency preparedness, fire response, and evacuation framework.
- `documents/akam/company-info/knowledge/waste-segregation-and-authorized-disposal-control.md` — waste classification, segregation, traceability, and disposal.
- `documents/akam/company-info/knowledge/water-use-and-wastewater-control-register.md` — water balance, discharge controls, and monitoring register.
- `documents/akam/company-info/knowledge/chemical-inventory-sds-and-storage-control.md` — chemical inventory, SDS, compatibility, and storage controls.
- `documents/akam/company-info/knowledge/management-of-change-risk-assessment.md` — cross-functional review and authorization of operational changes.
- `documents/akam/company-info/knowledge/management-review-and-action-tracking.md` — management review inputs, decisions, and action effectiveness.

## Additional resilience, compliance, and information-governance documents

- `documents/website-development/knowledge/it-backup-and-disaster-recovery-plan.md` — backup governance, recovery objectives, restore testing, and evidence.
- `documents/website-development/knowledge/cybersecurity-incident-response-playbook.md` — cyber incident triage, containment, recovery, and lessons learned.
- `documents/akam/company-info/knowledge/privacy-and-personal-data-handling-standard.md` — personal-data minimization, access, retention, and incident handling.
- `documents/website-development/knowledge/user-access-review-and-privileged-account-control.md` — account lifecycle, least privilege, privileged access, and revocation.
- `documents/website-development/knowledge/website-content-and-domain-change-control.md` — controlled public-site changes with explicit live-site authorization boundary.
- `documents/akam/company-info/knowledge/customer-data-retention-and-record-disposal-schedule.md` — retention schedule design, legal holds, and secure disposal.
- `documents/akam/company-info/knowledge/supplier-business-continuity-and-disruption-response.md` — critical supplier dependencies and disruption playbook.
- `documents/akam/company-info/knowledge/product-regulatory-and-customer-compliance-matrix.md` — product/customer requirements mapped to documentary evidence.
- `documents/akam/company-info/knowledge/customer-technical-document-and-certificate-issuance-control.md` — controlled issuance of specifications, COAs, and declarations.
- `documents/akam/company-info/knowledge/operational-risk-register-and-escalation-framework.md` — common risk statements, treatment, ownership, and escalation.
- `documents/akam/company-info/knowledge/safety-incident-and-near-miss-management.md` — مدیریت حادثه و شبه‌حادثه
- `documents/akam/company-info/knowledge/contractor-management-and-site-access.md` — مدیریت پیمانکاران و دسترسی
- `documents/akam/company-info/knowledge/permit-to-work-and-lockout-tagout.md` — مجوز کار و LOTO
- `documents/akam/company-info/knowledge/machinery-risk-assessment-and-guarding.md` — ارزیابی ریسک ماشین‌آلات
- `documents/akam/company-info/knowledge/emergency-response-fire-and-evacuation.md` — واکنش اضطراری و تخلیه
- `documents/akam/company-info/knowledge/waste-management-and-authorized-disposal.md` — مدیریت پسماند
- `documents/akam/company-info/knowledge/water-use-and-wastewater-control.md` — پایش آب و پساب
- `documents/akam/company-info/knowledge/chemical-management-and-safety-data-sheets.md` — مواد شیمیایی و SDS
- `documents/akam/company-info/knowledge/management-of-change-risk-assessment.md` — مدیریت تغییر
- `documents/akam/company-info/knowledge/management-review-and-action-tracking.md` — بازنگری مدیریت
- `documents/akam/company-info/knowledge/occupational-health-surveillance-and-fitness.md` — پایش سلامت شغلی و تناسب با کار
- `documents/akam/company-info/knowledge/personal-protective-equipment-selection-and-control.md` — انتخاب و کنترل PPE
- `documents/akam/company-info/knowledge/workplace-noise-and-hearing-conservation.md` — ارزیابی صدا و حفاظت شنوایی
- `documents/akam/company-info/knowledge/ergonomics-and-manual-handling-risk-control.md` — ارگونومی و جابه‌جایی دستی بار
- `documents/akam/company-info/knowledge/food-contact-and-regulatory-claims-approval.md` — تأیید ادعاهای تماس غذایی و مقرراتی
- `documents/akam/company-info/knowledge/product-shelf-life-and-storage-validation.md` — اعتبارسنجی عمر نگهداری محصول
- `documents/akam/company-info/knowledge/product-packaging-labeling-and-traceability.md` — بسته‌بندی، برچسب و ردیابی
- `documents/akam/company-info/knowledge/complaint-response-and-customer-communication-sop.md` — پاسخ‌گویی به شکایت مشتری
- `documents/akam/company-info/knowledge/product-liability-insurance-and-contract-risk.md` — مسئولیت محصول و ریسک بیمه‌ای
- `documents/akam/company-info/knowledge/business-ethics-conflict-of-interest-and-gifts.md` — اخلاق کسب‌وکار و تعارض منافع


## بسته اسناد حاکمیت فناوری اطلاعات و امنیت سایبری (۳۰ سند)
- [مدیریت دارایی IT](documents/website-development/knowledge/it-asset-inventory-and-lifecycle.md)
- [پشتیبان‌گیری و بازیابی](documents/website-development/knowledge/backup-restore-and-recovery-testing.md)
- [مدیریت دسترسی کاربران](documents/website-development/knowledge/user-access-provisioning-and-review.md)
- [پاسخ به رخداد امنیت و نشت داده](documents/website-development/knowledge/security-incident-and-data-breach-response.md)
- [امنیت وردپرس و افزونه‌ها](documents/website-development/knowledge/wordpress-website-security-and-plugin-governance.md)
- [کنترل تغییرات IT](documents/website-development/knowledge/it-change-release-and-rollback-control.md)
- [حساب‌های ممتاز و MFA](documents/website-development/knowledge/privileged-accounts-and-mfa-standard.md)
- [طبقه‌بندی اطلاعات و اشتراک امن](documents/akam/company-info/knowledge/information-classification-and-secure-sharing.md)
- [تداوم سرویس IT و بازیابی بحران](documents/website-development/knowledge/it-business-continuity-and-disaster-recovery.md)
- [نگهداری، حذف و آرشیو داده](documents/akam/company-info/knowledge/data-retention-deletion-and-archive-policy.md)
- [امنیت شبکه و تفکیک دسترسی](documents/website-development/knowledge/network-security-and-segmentation-baseline.md)
- [دسترسی راه دور و VPN](documents/website-development/knowledge/remote-access-and-vpn-governance.md)
- [امنیت ایمیل و مقابله با فیشینگ](documents/website-development/knowledge/email-domain-and-anti-phishing-controls.md)
- [امنیت نقاط پایانی](documents/website-development/knowledge/endpoint-security-and-malware-protection.md)
- [مدیریت آسیب‌پذیری و وصله](documents/website-development/knowledge/vulnerability-and-patch-management.md)
- [حاکمیت خدمات ابری و SaaS](documents/website-development/knowledge/cloud-saas-and-third-party-service-governance.md)
- [ارزیابی امنیتی تأمین‌کنندگان IT](documents/website-development/knowledge/vendor-it-security-assessment.md)
- [مخزن کد و مدیریت اسرار](documents/website-development/knowledge/source-code-repository-and-secret-management.md)
- [امنیت پایگاه داده](documents/akam/company-info/sql-audit/database-security-and-access-governance.md)
- [درخواست‌های حریم خصوصی](documents/akam/company-info/knowledge/privacy-data-subject-request-handling.md)
- [کیفیت داده و داده مرجع](documents/akam/company-info/knowledge/data-quality-and-master-data-governance.md)
- [ثبت رویداد و پایش](documents/website-development/knowledge/system-logging-monitoring-and-alerting.md)
- [دسترس‌پذیری و کارایی وب‌سایت](documents/website-development/knowledge/website-availability-and-performance-management.md)
- [مدیریت دامنه، DNS و TLS](documents/website-development/knowledge/domain-dns-and-tls-certificate-management.md)
- [خرید IT و مجوز نرم‌افزار](documents/website-development/knowledge/it-procurement-and-software-license-compliance.md)
- [امنیت دستگاه همراه و رسانه](documents/website-development/knowledge/mobile-device-and-removable-media-security.md)
- [میز خدمت IT](documents/website-development/knowledge/it-service-desk-request-and-escalation.md)
- [نقش‌ها و تفکیک وظایف IT](documents/website-development/knowledge/it-roles-responsibilities-and-separation-of-duties.md)
- [آموزش امنیت سایبری](documents/website-development/knowledge/cybersecurity-awareness-and-phishing-training.md)
- [دفتر ریسک IT](documents/website-development/knowledge/it-risk-register-and-control-exceptions.md)
- [ممیزی IT و آزمون کنترل‌ها](documents/website-development/knowledge/it-audit-evidence-and-control-testing.md)
- [فناوری منسوخ و پایان پشتیبانی](documents/website-development/knowledge/technology-obsolescence-and-end-of-life-plan.md)
- [پذیرش پروژه IT و معماری](documents/website-development/knowledge/it-project-intake-and-technology-architecture-review.md)
- [شاخص‌های فناوری و مرور خدمات](documents/website-development/knowledge/technology-kpi-and-service-review-dashboard.md)
- [ظرفیت و تقاضای IT](documents/website-development/knowledge/it-capacity-and-demand-planning.md)
- [مدیریت پیکربندی IT](documents/website-development/knowledge/it-configuration-and-baseline-management.md)
- [رسانه پشتیبان و کلید رمزنگاری](documents/website-development/knowledge/it-backup-media-and-encryption-key-management.md)
- [دسترسی پیمانکار و پشتیبانی راه دور](documents/website-development/knowledge/third-party-access-and-remote-support-control.md)
- [توسعه امن و بازبینی کد](documents/website-development/knowledge/software-development-secure-coding-and-review.md)
- [خروج دارایی و پاک‌سازی امن](documents/website-development/knowledge/it-asset-disposal-and-secure-sanitization.md)


## بسته ۳۰ سندی مهندسی محصول، اعتبارسنجی و انطباق فنی
- [product design input and requirements review](documents/akam/company-info/knowledge/product-design-input-and-requirements-review.md)
- [product design verification and validation](documents/akam/company-info/knowledge/product-design-verification-and-validation.md)
- [technical specification master and revision control](documents/akam/company-info/knowledge/technical-specification-master-and-revision-control.md)
- [polymer resin grade qualification](documents/akam/company-info/knowledge/polymer-resin-grade-qualification.md)
- [additive masterbatch and colorant qualification](documents/akam/company-info/knowledge/additive-masterbatch-and-colorant-qualification.md)
- [formulation recipe confidentiality and access](documents/akam/company-info/knowledge/formulation-recipe-confidentiality-and-access.md)
- [packaging product compatibility assessment](documents/akam/company-info/knowledge/packaging-product-compatibility-assessment.md)
- [print color management and approval](documents/akam/company-info/knowledge/print-color-management-and-approval.md)
- [artwork barcode and variable data verification](documents/akam/company-info/knowledge/artwork-barcode-and-variable-data-verification.md)
- [lamination bond strength validation](documents/akam/company-info/knowledge/lamination-bond-strength-validation.md)
- [heat seal strength and leak integrity validation](documents/akam/company-info/knowledge/heat-seal-strength-and-leak-integrity-validation.md)
- [dimensional tolerance and measurement plan](documents/akam/company-info/knowledge/dimensional-tolerance-and-measurement-plan.md)
- [test method development and validation](documents/akam/company-info/knowledge/test-method-development-and-validation.md)
- [laboratory sample identification and chain of custody](documents/akam/company-info/knowledge/laboratory-sample-identification-and-chain-of-custody.md)
- [external testing laboratory qualification](documents/akam/company-info/knowledge/external-testing-laboratory-qualification.md)
- [measurement system analysis and gauge r and r](documents/akam/company-info/knowledge/measurement-system-analysis-and-gauge-r-and-r.md)
- [statistical process control chart selection](documents/akam/company-info/knowledge/statistical-process-control-chart-selection.md)
- [process capability study and interpretation](documents/akam/company-info/knowledge/process-capability-study-and-interpretation.md)
- [first article inspection and approval](documents/akam/company-info/knowledge/first-article-inspection-and-approval.md)
- [production line trial protocol](documents/akam/company-info/knowledge/production-line-trial-protocol.md)
- [pilot production and commercial readiness gate](documents/akam/company-info/knowledge/pilot-production-and-commercial-readiness-gate.md)
- [engineering to production technology transfer](documents/akam/company-info/knowledge/engineering-to-production-technology-transfer.md)
- [product deviation and temporary concession control](documents/akam/company-info/knowledge/product-deviation-and-temporary-concession-control.md)
- [customer technical data sheet authoring and approval](documents/akam/company-info/knowledge/customer-technical-data-sheet-authoring-and-approval.md)
- [safety data sheet and chemical hazard information control](documents/akam/company-info/knowledge/safety-data-sheet-and-chemical-hazard-information-control.md)
- [regulatory market access and product compliance matrix](documents/akam/company-info/knowledge/regulatory-market-access-and-product-compliance-matrix.md)
- [restricted substances and material declarations](documents/akam/company-info/knowledge/restricted-substances-and-material-declarations.md)
- [recycled content and circularity claim substantiation](documents/akam/company-info/knowledge/recycled-content-and-circularity-claim-substantiation.md)
- [environmental product claims review and evidence](documents/akam/company-info/knowledge/environmental-product-claims-review-and-evidence.md)
- [product performance claim evidence dossier](documents/akam/company-info/knowledge/product-performance-claim-evidence-dossier.md)

## بسته دانش توسعه سازمانی، منابع انسانی و راهبرد

### منابع انسانی و روابط کار
- [workforce-planning-and-headcount-governance](documents/akam/company-info/knowledge/workforce-planning-and-headcount-governance.md)
- [job-analysis-and-role-description-standard](documents/akam/company-info/knowledge/job-analysis-and-role-description-standard.md)
- [competency-framework-and-skills-matrix](documents/akam/company-info/knowledge/competency-framework-and-skills-matrix.md)
- [training-needs-analysis-and-annual-plan](documents/akam/company-info/knowledge/training-needs-analysis-and-annual-plan.md)
- [employee-onboarding-and-probation-review](documents/akam/company-info/knowledge/employee-onboarding-and-probation-review.md)
- [employee-performance-management-cycle](documents/akam/company-info/knowledge/employee-performance-management-cycle.md)
- [employee-feedback-and-engagement-listening](documents/akam/company-info/knowledge/employee-feedback-and-engagement-listening.md)
- [internal-communication-and-management-cascade](documents/akam/company-info/knowledge/internal-communication-and-management-cascade.md)
- [employee-recognition-and-reward-governance](documents/akam/company-info/knowledge/employee-recognition-and-reward-governance.md)
- [employee-grievance-and-workplace-conflict-resolution](documents/akam/company-info/knowledge/employee-grievance-and-workplace-conflict-resolution.md)
- [labor-relations-and-employment-compliance-register](documents/akam/company-info/knowledge/labor-relations-and-employment-compliance-register.md)
- [contractor-workforce-qualification-and-control](documents/akam/company-info/knowledge/contractor-workforce-qualification-and-control.md)
- [succession-planning-and-critical-role-coverage](documents/akam/company-info/knowledge/succession-planning-and-critical-role-coverage.md)
- [knowledge-transfer-and-expert-dependency-reduction](documents/akam/company-info/knowledge/knowledge-transfer-and-expert-dependency-reduction.md)
- [organizational-change-and-restructuring-governance](documents/akam/company-info/knowledge/organizational-change-and-restructuring-governance.md)
- [labor-productivity-and-workload-analysis](documents/akam/company-info/knowledge/labor-productivity-and-workload-analysis.md)
- [shift-pattern-and-fatigue-risk-management](documents/akam/company-info/knowledge/shift-pattern-and-fatigue-risk-management.md)
- [workplace-conduct-and-respectful-workplace-standard](documents/akam/company-info/knowledge/workplace-conduct-and-respectful-workplace-standard.md)
- [employee-wellbeing-and-workplace-support-framework](documents/akam/company-info/knowledge/employee-wellbeing-and-workplace-support-framework.md)
- [employee-exit-clearance-and-knowledge-recovery](documents/akam/company-info/knowledge/employee-exit-clearance-and-knowledge-recovery.md)

### مدیریت دانش، بهبود مستمر و راهبرد
- [organizational-knowledge-management-system](documents/akam/company-info/knowledge/organizational-knowledge-management-system.md)
- [documented-lessons-learned-and-after-action-review](documents/akam/company-info/knowledge/documented-lessons-learned-and-after-action-review.md)
- [continuous-improvement-idea-and-kaizen-governance](documents/akam/company-info/knowledge/continuous-improvement-idea-and-kaizen-governance.md)
- [strategic-planning-and-objective-cascade](documents/akam/company-info/knowledge/strategic-planning-and-objective-cascade.md)
- [management-objectives-and-key-results-review](documents/akam/company-info/knowledge/management-objectives-and-key-results-review.md)
- [portfolio-and-project-prioritization-framework](documents/akam/company-info/knowledge/portfolio-and-project-prioritization-framework.md)
- [project-charter-and-stage-gate-control](documents/akam/company-info/knowledge/project-charter-and-stage-gate-control.md)
- [capital-investment-post-completion-review](documents/akam/company-info/knowledge/capital-investment-post-completion-review.md)
- [business-model-and-value-proposition-review](documents/akam/company-info/knowledge/business-model-and-value-proposition-review.md)
- [management-decision-rights-and-delegation-framework](documents/akam/company-info/knowledge/management-decision-rights-and-delegation-framework.md)

این ۳۰ سند چارچوب‌های پیشنهادی‌اند؛ وجود فرایند، ساختار، مزایا یا سامانه متناظر در شرکت را اثبات نمی‌کنند و باید متناسب با قوانین و اختیارات مصوب بررسی شوند.

## بسته ۷۰ سندی تکمیل اطلاعات واقعی کارخانه، تولید، کیفیت و کسب‌وکار

این بسته عمدتاً **قالب جمع‌آوری و راستی‌آزمایی داده‌های داخلی** است، نه ادعای اینکه داده‌ها یا فرایندهای مندرج هم‌اکنون در شرکت وجود دارند. مقادیر باید از مدارک واقعی، اندازه‌گیری معتبر و صاحبان داده دریافت شوند.

### ثبت اطلاعات کارخانه و تجهیزات
- [plant-site-and-facility-master-register](documents/akam/company-info/knowledge/plant-site-and-facility-master-register.md)
- [production-line-technical-configuration-record](documents/akam/company-info/knowledge/production-line-technical-configuration-record.md)
- [production-machinery-and-equipment-asset-register](documents/akam/company-info/knowledge/production-machinery-and-equipment-asset-register.md)
- [equipment-nameplate-and-manual-evidence-index](documents/akam/company-info/knowledge/equipment-nameplate-and-manual-evidence-index.md)
- [plant-layout-and-material-flow-validation](documents/akam/company-info/knowledge/plant-layout-and-material-flow-validation.md)
- [utilities-capacity-and-consumption-baseline](documents/akam/company-info/knowledge/utilities-capacity-and-consumption-baseline.md)
- [equipment-criticality-and-spare-parts-classification](documents/akam/company-info/knowledge/equipment-criticality-and-spare-parts-classification.md)
- [equipment-commissioning-and-acceptance-dossier](documents/akam/company-info/knowledge/equipment-commissioning-and-acceptance-dossier.md)
- [facility-maintenance-and-inspection-calendar](documents/akam/company-info/knowledge/facility-maintenance-and-inspection-calendar.md)
- [plant-permits-and-statutory-inspection-register](documents/akam/company-info/knowledge/plant-permits-and-statutory-inspection-register.md)

### فرایند و سوابق تولید
- [extrusion-process-flow-and-operation-map](documents/akam/company-info/knowledge/extrusion-process-flow-and-operation-map.md)
- [product-family-process-routing-master](documents/akam/company-info/knowledge/product-family-process-routing-master.md)
- [production-recipe-and-machine-setting-capture](documents/akam/company-info/knowledge/production-recipe-and-machine-setting-capture.md)
- [production-startup-and-stabilization-record](documents/akam/company-info/knowledge/production-startup-and-stabilization-record.md)
- [production-changeover-time-and-loss-study](documents/akam/company-info/knowledge/production-changeover-time-and-loss-study.md)
- [production-order-consumption-and-output-reconciliation](documents/akam/company-info/knowledge/production-order-consumption-and-output-reconciliation.md)
- [film-roll-winding-and-roll-build-acceptance](documents/akam/company-info/knowledge/film-roll-winding-and-roll-build-acceptance.md)
- [production-line-speed-and-throughput-study](documents/akam/company-info/knowledge/production-line-speed-and-throughput-study.md)
- [production-downtime-event-coding-dictionary](documents/akam/company-info/knowledge/production-downtime-event-coding-dictionary.md)
- [production-order-traveler-and-batch-record-content](documents/akam/company-info/knowledge/production-order-traveler-and-batch-record-content.md)

### مواد اولیه و زنجیره تأمین فنی
- [polymer-resin-approved-grade-master](documents/akam/company-info/knowledge/polymer-resin-approved-grade-master.md)
- [raw-material-supplier-and-manufacturer-identity-map](documents/akam/company-info/knowledge/raw-material-supplier-and-manufacturer-identity-map.md)
- [raw-material-technical-data-sheet-library](documents/akam/company-info/knowledge/raw-material-technical-data-sheet-library.md)
- [raw-material-certificate-of-analysis-register](documents/akam/company-info/knowledge/raw-material-certificate-of-analysis-register.md)
- [raw-material-lot-traceability-and-consumption-link](documents/akam/company-info/knowledge/raw-material-lot-traceability-and-consumption-link.md)
- [polymer-additive-and-masterbatch-function-register](documents/akam/company-info/knowledge/polymer-additive-and-masterbatch-function-register.md)
- [recycled-material-source-and-content-verification](documents/akam/company-info/knowledge/recycled-material-source-and-content-verification.md)
- [raw-material-storage-condition-and-shelf-life-record](documents/akam/company-info/knowledge/raw-material-storage-condition-and-shelf-life-record.md)
- [incoming-material-sampling-and-test-plan](documents/akam/company-info/knowledge/incoming-material-sampling-and-test-plan.md)
- [raw-material-nonconformity-and-supplier-claim-dossier](documents/akam/company-info/knowledge/raw-material-nonconformity-and-supplier-claim-dossier.md)

### آزمون، کیفیت و مشخصات محصول
- [product-specification-parameter-and-tolerance-master](documents/akam/company-info/knowledge/product-specification-parameter-and-tolerance-master.md)
- [stretch-film-performance-test-data-register](documents/akam/company-info/knowledge/stretch-film-performance-test-data-register.md)
- [shrink-film-shrinkage-and-seal-test-register](documents/akam/company-info/knowledge/shrink-film-shrinkage-and-seal-test-register.md)
- [silage-film-wrap-and-field-performance-record](documents/akam/company-info/knowledge/silage-film-wrap-and-field-performance-record.md)
- [polyethylene-film-dimensional-and-optical-test-register](documents/akam/company-info/knowledge/polyethylene-film-dimensional-and-optical-test-register.md)
- [laboratory-equipment-and-method-capability-matrix](documents/akam/company-info/knowledge/laboratory-equipment-and-method-capability-matrix.md)
- [product-sample-retention-and-reference-library-index](documents/akam/company-info/knowledge/product-sample-retention-and-reference-library-index.md)
- [quality-control-plan-by-product-and-process-stage](documents/akam/company-info/knowledge/quality-control-plan-by-product-and-process-stage.md)
- [customer-product-approval-and-specification-signoff](documents/akam/company-info/knowledge/customer-product-approval-and-specification-signoff.md)
- [quality-test-result-review-and-release-decision](documents/akam/company-info/knowledge/quality-test-result-review-and-release-decision.md)

### ظرفیت و برنامه‌ریزی تولید
- [production-capacity-by-product-and-line-study](documents/akam/company-info/knowledge/production-capacity-by-product-and-line-study.md)
- [production-capacity-loss-tree-and-oee-baseline](documents/akam/company-info/knowledge/production-capacity-loss-tree-and-oee-baseline.md)
- [production-demand-and-capacity-scenario-model](documents/akam/company-info/knowledge/production-demand-and-capacity-scenario-model.md)
- [production-schedule-adherence-and-attainment-analysis](documents/akam/company-info/knowledge/production-schedule-adherence-and-attainment-analysis.md)
- [production-bottleneck-identification-and-validation](documents/akam/company-info/knowledge/production-bottleneck-identification-and-validation.md)
- [production-labor-and-machine-hour-cost-allocation](documents/akam/company-info/knowledge/production-labor-and-machine-hour-cost-allocation.md)
- [production-waste-yield-by-product-and-process-stage](documents/akam/company-info/knowledge/production-waste-yield-by-product-and-process-stage.md)
- [production-maintenance-window-and-capacity-impact-plan](documents/akam/company-info/knowledge/production-maintenance-window-and-capacity-impact-plan.md)
- [production-order-priority-and-finite-scheduling-inputs](documents/akam/company-info/knowledge/production-order-priority-and-finite-scheduling-inputs.md)
- [production-plan-variance-and-recovery-action-register](documents/akam/company-info/knowledge/production-plan-variance-and-recovery-action-register.md)

### مشتری، فروش و صادرات
- [customer-account-and-contact-master-data-audit](documents/akam/company-info/knowledge/customer-account-and-contact-master-data-audit.md)
- [customer-segmentation-and-industry-application-profile](documents/akam/company-info/knowledge/customer-segmentation-and-industry-application-profile.md)
- [customer-demand-forecast-and-confidence-register](documents/akam/company-info/knowledge/customer-demand-forecast-and-confidence-register.md)
- [customer-complaint-cost-and-commercial-impact-analysis](documents/akam/company-info/knowledge/customer-complaint-cost-and-commercial-impact-analysis.md)
- [customer-trial-to-contract-conversion-tracking](documents/akam/company-info/knowledge/customer-trial-to-contract-conversion-tracking.md)
- [quotation-win-loss-and-price-realization-analysis](documents/akam/company-info/knowledge/quotation-win-loss-and-price-realization-analysis.md)
- [customer-contract-volume-and-service-obligation-register](documents/akam/company-info/knowledge/customer-contract-volume-and-service-obligation-register.md)
- [export-shipment-document-and-customs-data-pack](documents/akam/company-info/knowledge/export-shipment-document-and-customs-data-pack.md)
- [export-country-market-access-and-customer-requirements](documents/akam/company-info/knowledge/export-country-market-access-and-customer-requirements.md)
- [sales-margin-and-customer-profitability-by-account](documents/akam/company-info/knowledge/sales-margin-and-customer-profitability-by-account.md)

### مالی، خرید و راستی‌آزمایی
- [product-standard-cost-and-bill-of-materials-validation](documents/akam/company-info/knowledge/product-standard-cost-and-bill-of-materials-validation.md)
- [actual-product-cost-variance-and-bridge-analysis](documents/akam/company-info/knowledge/actual-product-cost-variance-and-bridge-analysis.md)
- [procurement-spend-category-and-contract-register](documents/akam/company-info/knowledge/procurement-spend-category-and-contract-register.md)
- [supplier-lead-time-and-delivery-performance-scorecard](documents/akam/company-info/knowledge/supplier-lead-time-and-delivery-performance-scorecard.md)
- [supplier-price-index-and-material-cost-driver-monitor](documents/akam/company-info/knowledge/supplier-price-index-and-material-cost-driver-monitor.md)
- [cash-conversion-cycle-and-working-capital-data-pack](documents/akam/company-info/knowledge/cash-conversion-cycle-and-working-capital-data-pack.md)
- [customer-credit-limit-and-overdue-exposure-review](documents/akam/company-info/knowledge/customer-credit-limit-and-overdue-exposure-review.md)
- [insurance-coverage-and-asset-risk-schedule](documents/akam/company-info/knowledge/insurance-coverage-and-asset-risk-schedule.md)
- [management-data-source-and-reporting-reconciliation](documents/akam/company-info/knowledge/management-data-source-and-reporting-reconciliation.md)
- [company-fact-evidence-and-claim-verification-register](documents/akam/company-info/knowledge/company-fact-evidence-and-claim-verification-register.md)

## پرونده ۷۰گانه اطلاعات اصلی شرکت آکام‌پک

- [فهرست کامل ۷۰ پرونده اطلاعات اصلی شرکت](documents/akam/company-info/knowledge/company-core/README.md)
- این بسته بر هویت، سبد محصولات، مشخصات منتشرشده محصولات، اطلاعات عمومی تولید و کیفیت، صادرات، نمایشگاه‌ها و محتوای رسمی آکام‌پک متمرکز است.
- منابع این بسته محدود به وب‌سایت/وبلاگ رسمی آکام‌پک و اظهارات مدیر فروش مورد تأیید مالک است؛ منابع شرکت‌های دیگر وارد نشده‌اند.
- تعارض‌ها و ادعاهای نیازمند مدرک، از جمله تاریخچه شرکت، ظرفیت خطوط، ضخامت استرچ، رنگ سیلاژ و ارقام صادرات، به‌عنوان موارد نیازمند تأیید حفظ شده‌اند.

## آخرین تکمیل بانک دانش — 2026-11-08

- 11 پرونده تکمیلی درباره SQL تاریخی شرکت و محتوای سایت اصلی در `knowledge/company-core/` ثبت شد؛ فهرست آن‌ها در [نمایه پرونده‌های اطلاعات اصلی شرکت](documents/akam/company-info/knowledge/company-core/README.md) آمده است.
- دریافت مجدد فایل SQL در این نوبت محتوای خالی برگرداند؛ یافته‌های SQL همچنان بر گزارش ممیزی قبلی متکی‌اند و برای تحلیل تازه، نسخه امن و قابل‌خواندن یا export انتخابی لازم است.
- صفحات رسمی درباره ما، تماس، نمایشگاه، صفحه اصلی و صفحات محصول PE و شرینک بازبینی شدند. ضمانت ۶ماهه و ارقام تجاری/ظرفیت فقط به‌عنوان موارد اعلام‌شده در سایت ثبت شده‌اند.
- فقط منابع رسمی آکام‌پک و سوابق SQL خود مخزن استفاده شدند؛ سایت زنده تغییری نکرد.

## تکمیل بانک دانش آکام‌پک — 2026-11-08
- ده پرونده جدید درباره ادعاها و اطلاعات جاری صفحات رسمی شرکت در `knowledge/company-core/` ثبت شد؛ فهرست و لینک‌ها: [پرونده اطلاعات اصلی شرکت](documents/akam/company-info/knowledge/company-core/README.md).
- SQL موجود در مخزن یک snapshot تاریخی با اشاره به `new.akampack.com` است، نه دیتابیس جاری سایت اصلی. یافته‌های غیرحساس آن در گزارش ممیزی ثبت شده‌اند؛ داده‌های خصوصی و credentialها نباید استخراج یا منتشر شوند.
- در سایت اصلی، گارانتی کیفیت ۶ماهه و شرایط پرداخت توافقی/مرحله‌ای در FAQ اعلام شده‌اند؛ اختلاف ظرفیت PE و شماره تلفن صفحات همچنان باز است.

## بازبینی صفحات جاری محصولات — 2026-11-08
ده پرونده تکمیلی از صفحات رسمی استرچ، شرینک، PE و سیلاژ در [بانک دانش شرکت](documents/akam/company-info/knowledge/company-core/README.md) ثبت شد. موارد نیازمند تطبیق شامل ضخامت استرچ، رنگ‌های سیلاژ، ظرفیت مستقل سیلاژ و مرزبندی توضیحات عمومی PVC/POF با محصول PE شرینک است.

## تکمیل آرشیو رسمی وبلاگ و نمایشگاه — 2026-11-08
سه صفحه آرشیو وبلاگ و صفحه نمایشگاه بررسی و ده پرونده در [بانک دانش شرکت](documents/akam/company-info/knowledge/company-core/README.md) ثبت شد؛ شامل فهرست ۱۸ مقاله مشاهده‌شده و سوابق نمایشگاهی اعلام‌شده برای ۱۴۰۳ و ۱۴۰۴.

## ممیزی چندزبانگی سایت — 2026-11-08
نسخه انگلیسی و دو مسیر عربی بررسی شدند؛ ده پرونده درباره تفاوت منو، صفحات محصول و تماس در [بانک دانش شرکت](documents/akam/company-info/knowledge/company-core/README.md) ثبت شد. ساختار انگلیسی و فارسی یکسان نیست و وضعیت مسیرهای عربی هنوز نیازمند بررسی فنی است.

## تکمیل ممیزی SQL تاریخی — 2026-11-08
محتوای blob فایل SQL بازیابی و شمارش‌های جدول `won_posts` دوباره کنترل شد. ده سند تکمیلی درباره فهرست صفحات منتشرشده، نوع/وضعیت محتوا، تنظیم صفحه خانه/وبلاگ، metadata صفحه‌ساز، وضعیت امنیت مخزن و محدودیت رسانه‌ها در پوشه `knowledge/` اضافه شد. مرجع اصلی: [گزارش ممیزی دیتابیس](documents/akam/company-info/sql-audit/wordpress-database-audit.md) و [چک‌لیست تکمیل ممیزی](documents/akam/company-info/sql-audit/database-review-completion-checklist.md).

## تکمیل ممیزی صفحات اصلی چندزبانه — 2026-11-08
صفحه‌های ریشه فارسی، انگلیسی و عربی بازبینی شدند؛ ده پرونده درباره تفاوت سبد محصول، نام شرکت، اطلاعات تماس و لینک قدیمی CTA انگلیسی در [بانک دانش شرکت](documents/akam/company-info/knowledge/company-core/README.md) ثبت شد.

## URLهای مشاهده‌شده از سایت زنده — 2026-11-08
فهرست مسیرهای فارسی، انگلیسی و عربی که واقعاً مشاهده شده‌اند و مقصدهای مشکوک در [دفتر موجودی URL و نگاشت مهاجرت](documents/akam/website-development/knowledge/url-migration-inventory.md) ثبت شدند. Sitemapها از ابزار قابل دریافت نبودند؛ این فهرست هنوز crawl کامل نیست.

## تکمیل ممیزی عربی و تاریخچه نسخه قدیمی انگلیسی — 2026-11-08
زیرصفحه‌های عربی درباره ما و تماس از منوی سایت باز شدند؛ ده پرونده درباره ادعاهای عربی، اختلاف شماره‌های سربرگ/footer و روایت قدیمی تاریخچه انگلیسی در [بانک دانش شرکت](documents/akam/company-info/knowledge/company-core/README.md) ثبت شد.

## شواهد placeholder در SQL تاریخی — 2026-11-08
دو سند تکمیلی درباره اطلاعات تماس نمونه، متن‌های دمو و دو رکورد «صفحه اصلی» در [گزارش‌های دیتابیس](documents/akam/company-info/sql-audit/database-review-completion-checklist.md) ثبت شد؛ محتوای این صفحات نباید بدون تطبیق با سایت زنده مهاجرت شود.

## تکمیل ممیزی صفحات محصول عربی — 2026-11-08
ده پرونده درباره صفحات استرچ و سیلاژ عربی، ادعاهای زیست‌تخریب‌پذیری/سلفون صنعتی و مرز انطباق غذایی/دارویی در [بانک دانش شرکت](documents/akam/company-info/knowledge/company-core/README.md) ثبت شد.

- [بازبینی محتوای صفحات منتشرشده در SQL تاریخی](documents/akam/company-info/sql-audit/database-published-page-content-audit.md) — تشخیص متن‌های demo و placeholder در صفحات قدیمی و تفکیک آن‌ها از محتوای جاری آکام‌پک.
## پروفایل سلیقه و ترجیحات خلاقانه

- [پروفایل سلیقه و ترجیحات خلاقانه کاربر](documents/user-preferences/CREATIVE_PROFILE.md) — مرجع زنده برای ترجیحات طراحی سایت، ویدئو، متن تبلیغاتی، گرافیک و شیوه همکاری؛ با بازخوردهای جدید اصلاح می‌شود.

## مستندات دسته‌بندی‌شده

نقطه ورود رسمی مستندات پروژه از دو پوشه [company-info](documents/akam/company-info/README.md) و [website-development](documents/website-development/README.md) است؛ اطلاعات شرکت در اولی و تمام مستندات فنی سایت در دومی نگهداری می‌شوند.


## ساختار فعلی اسناد

- `documents/akam/company-info/`: تمام اسناد اطلاعات شرکت، محصولات، فروش، تولید، کیفیت، بازار و عملیات.
- `documents/website-development/`: تمام اسناد فنی سایت، WordPress، توسعه، چندزبانگی، امنیت، دیتابیس و ممیزی SQL.
- فایل SQL خام پس از تکمیل ممیزی از نسخه فعلی شاخه main حذف شد؛ گزارش‌های غیرحساس و یافته‌های مستند در `documents/akam/company-info/sql-audit/` باقی مانده‌اند. نسخه‌های تاریخی ممکن است هنوز در Git history باشند.
## راهنمای ورود مدل هوش مصنوعی و نقشه منابع — بازبینی 2026-11-18

اگر فقط یک فایل را به مدل تازه‌وارد می‌دهید، AI_START_HERE.md را بدهید. این فایل راهنمای اجرای کار است و مدل را به منابع مرجع هدایت می‌کند؛ اما به‌تنهایی جایگزین خواندن بانک دانش، گالری تصاویر یا وضعیت واقعی GitHub نیست. برای شروع کامل، مدل باید بعد از آن PROJECT_HANDOFF.md و اسناد متناسب با کار را بخواند.

نقشه مسیرهای شناخت:
- شناخت شرکت و واقعیت‌ها: documents/akam/company-info/COMPANY_KNOWLEDGE.md و documents/akam/company-info/knowledge/
- شناخت توسعه وب: documents/website-development/
- اسکرین‌شات‌های سایت قبلی: Website Screen/ (۸ فایل تصویری در بازبینی 2026-11-18)
- گالری تصاویر منتخب: image-documentation/index.html و image-documentation/README.md
- تصاویر قابل استفاده در طراحی: theme/img/
- دموهای HTML و فهرست آن‌ها: theme/ و theme/README.md
- حذف‌ها و یادداشت‌های بازبینی دمو: theme/DEMO-REVIEW-REPORT.json

وضعیت شمارش‌شده در شاخه main در 2026-11-18: ۳۹ فایل HTML شماره‌دار در theme/ (از جمله 70.html)، ۷۸ تصویر در theme/img/ و ۷۷ تصویر یکتای نمایش‌داده‌شده در گالری. 49.webp در پوشه تصاویر موجود است اما هنوز در گالری دسته‌بندی نشده؛ تا بررسی بصری، از محتوای آن نتیجه‌گیری نکن. 67.html و 68.html در درخت جاری وجود ندارند. این اعداد وضعیت همان تاریخ‌اند و در هر کار جدید باید دوباره از درخت GitHub استخراج شوند.

## ساختار فعلی تصاویر و آرشیو

- `theme/img/`: تنها محل تصاویر منتخب قابل استفاده در طراحی صفحات جدید.
- `Website Screen/`: فقط اسکرین‌شات‌های WebP صفحات قدیمی سایت؛ عکس کارخانه یا محصول مستقل نیست.
- `image-documentation/`: گالری و راهنمای شناسایی تصاویر موجود در `theme/img/`.
- پوشه عمومی `img/` در ریشه مخزن دیگر وجود ندارد و مسیر جاری تصاویر نیست. مسیرهای `img/...` داخل فایل‌های HTML پوشه `theme/` نسبت به همان پوشه‌اند و به `theme/img/...` resolve می‌شوند.
- برای جزئیات و ترتیب مطالعه، فقط از `AI_START_HERE.md` شروع کنید.
