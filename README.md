# Akampack CMS

پروژه بازطراحی و توسعه سامانه اختصاصی مدیریت محتوای وب‌سایت آکام‌پک.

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

- [استانداردهای توسعه رابط کاربری](DEVELOPMENT_STANDARDS.md) — قوانین ثابت CSS، استفاده مجدد از کلاس‌ها، سرعت، طراحی مدرن و تجربه موبایل.
- [معماری چندزبانه](MULTILINGUAL.md) — مسیرهای فارسی/انگلیسی/عربی، ترجمه‌ها، تغییر زبان بدون بارگذاری کامل و سئوی چندزبانه.
- [شناخت کسب‌وکار و هویت محتوایی آکام‌پک](COMPANY_KNOWLEDGE.md) — مرجع گردآوری و تحلیل ویس‌ها، اطلاعات شرکت، محصولات، مخاطبان، مزیت‌ها و محتوای فعلی پیش از طراحی.
- فایل‌های `REQUIREMENTS.md`، `SEO.md`، `DATABASE.md`، `API.md` و `CHANGELOG.md` در مراحل بعدی تکمیل خواهند شد.

## بانک دانش و ممیزی وضع موجود

- [مرجع شناخت شرکت آکام‌پک](COMPANY_KNOWLEDGE.md) — اطلاعات کسب‌وکار، محصولات، شواهد و اسناد تخصصی.
- [گزارش ممیزی ساختاری دیتابیس وردپرس](knowledge/wordpress-database-audit.md) — یافته‌های snapshot تاریخی؛ نه وضعیت قطعی سایت زنده.
- [چک‌لیست تکمیل ممیزی دیتابیس](knowledge/database-review-completion-checklist.md) — مرز بررسی انجام‌شده و دروازه‌های باز.
- [درخواست امن اطلاعات از مدیر فنی](knowledge/database-safe-evidence-request.md) — قالب حداقل ورودی مجاز برای تطبیق با محیط زنده؛ بدون dump کامل یا داده حساس.

**وضعیت مهم:** بررسی snapshot تاریخی مستند شده است، اما ممیزی دیتابیس زنده و تعیین تکلیف امنیت dump هنوز تأیید نشده‌اند. برای ادامه، ابتدا راهنمای تحویل پروژه و الزامات امنیتی را مطالعه کنید.

- [راهنمای نیازسنجی و فروش](knowledge/sales-guidance.md) — چارچوب عملی پیشنهادی برای نیازسنجی و انتخاب چهار خانواده محصول؛ هنوز دستورالعمل مصوب نیست.
- [پرونده‌های محصولات](knowledge/products/README.md) — سبد محصولات و وضعیت اطلاعات هر محصول.

## تکمیل‌های عملیاتی بانک دانش

- [بازنگری الزامات اختصاصی مشتری و سفارش](knowledge/customer-specific-requirements-and-order-review-register.md) — ثبت نیاز مشتری، امکان‌سنجی سفارش، تأیید نمونه و انتقال کنترل‌شده مشخصات به تولید.
- [چارچوب کنترل مستندات و نگهداری سوابق](knowledge/document-control-and-record-retention-framework.md) — چرخه نسخه‌بندی، تصویب، دسترسی، بازیابی و نگهداری سوابق؛ چارچوب پیشنهادی تا زمان تصویب داخلی.

- [قالب بهای سفارش و بازنگری پیشنهاد قیمت](knowledge/quotation-costing-and-margin-review-template.md) — تفکیک مواد، زمان ماشین، خدمات، سربار، حمل، حساسیت هزینه و تأیید مالی؛ بدون نرخ یا حاشیه سود ساختگی.

- [الگوی بودجه عملیاتی و پایش انحراف](knowledge/operational-budget-and-variance-monitoring-template.md) — بودجه/واقعی، انحراف قیمت و مصرف، هزینه واحد و اقدام اصلاحی؛ بدون نرخ یا هدف ساختگی.
- [الگوی پیش‌بینی فروش و برنامه‌ریزی تقاضا](knowledge/sales-forecast-and-demand-planning-template.md) — تفکیک سفارش قطعی از فرصت و forecast و تبدیل تقاضا به نیاز مواد و ظرفیت.
- [الگوی تحویل به‌موقع و تحلیل تأخیر سفارش](knowledge/on-time-delivery-and-order-delay-analysis-template.md) — تعریف OTD، ثبت موعد مبنا، طبقه‌بندی علل تأخیر و پیگیری اقدامات.
- [الگوی ممیزی داخلی فرایندها](knowledge/internal-process-audit-and-action-tracking-template.md) — برنامه ممیزی مبتنی بر ریسک، ثبت شواهد عینی، عدم انطباق و اثربخشی اقدام.

- [پیش‌بینی جریان نقد و سرمایه در گردش](knowledge/working-capital-and-cash-flow-forecast-template.md) — زمان‌بندی دریافت/پرداخت، سناریوهای نقدینگی و کنترل مطالبات/موجودی/بدهی؛ بدون داده مالی محرمانه.
- [تحلیل بازده تولید و بهره‌وری مواد](knowledge/production-yield-and-material-efficiency-analysis-template.md) — تراز جرمی، بازده محصول سالم، مصرف ویژه و تحلیل علل ضایعات.
- [کنترل اعتبار مشتری و وصول مطالبات](knowledge/customer-credit-and-collections-control-template.md) — ارزیابی ریسک اعتباری، دفتر سررسید و گردش پیگیری با رعایت محرمانگی و اختیارات مصوب.
- [پایش مصرف انرژی و هزینه تأسیسات](knowledge/energy-consumption-and-utility-cost-monitoring-template.md) — قرائت کنتورها، مصرف ویژه، تخصیص شفاف و تحلیل انحراف انرژی.

- [ماتریس آموزش، شایستگی و مجوز انجام کار](knowledge/training-competency-and-authorization-matrix.md) — ثبت آموزش، ارزیابی عملی و محدوده مجاز فعالیت؛ بدون ادعای صلاحیت واقعی کارکنان.
- [چارچوب ایمنی و گزارش حادثه/شبه‌حادثه](knowledge/workplace-safety-and-incident-reporting-template.md) — ثبت خطر، مهار فوری، تحلیل علل و پیگیری کنترل‌ها؛ جایگزین ارزیابی تخصصی یا رویه قانونی نیست.
- [دفتر رضایت مشتری و صدای مشتری](knowledge/customer-satisfaction-and-voice-of-customer-register.md) — ثبت بازخورد، سنجش شفاف، تحلیل موضوعات و پیگیری بهبود با رعایت محرمانگی.
- [راهنمای آمادگی فراخوان و اقدام در بازار](knowledge/product-recall-and-field-action-playbook.md) — ردیابی دامنه، مهار، ارزیابی تصمیم، اطلاع‌رسانی و اثربخشی؛ چارچوب پیشنهادی.

- [کنترل ضایعات، پسماند و بازیافت](knowledge/waste-environmental-and-recycling-control-template.md) — شناسایی جریان‌ها، ثبت مقدار و مقصد، تفکیک و کنترل تحویل؛ بدون ادعای مجوز یا عملکرد واقعی.
- [چارچوب امنیت اطلاعات و کنترل دسترسی](knowledge/information-security-and-access-control-framework.md) — طبقه‌بندی داده، حداقل دسترسی، حفاظت اسرار، پشتیبان و مدیریت رخداد.
- [دفتر الزامات قانونی، مقرراتی و قراردادی](knowledge/legal-regulatory-and-contractual-obligations-register.md) — ثبت منبع رسمی، دامنه کاربرد، مالک پایش، مدرک انطباق و شکاف‌ها.
- [الگوی مرجوعی و لجستیک معکوس](knowledge/returns-reverse-logistics-and-disposition-template.md) — دریافت و قرنطینه برگشتی، بررسی فنی، تعیین تکلیف و اتصال به شکایت/بچ.

- [راهنمای سرمایه‌گذاری تجهیزات و CAPEX](knowledge/capital-expenditure-and-equipment-investment-playbook.md) — ارزیابی گزینه‌ها، هزینه کل مالکیت، تصویب، پذیرش و ارزیابی پس از نصب.
- [کنترل تغییر مشتری و تأیید محصول](knowledge/customer-change-control-and-product-approval-workflow.md) — ثبت تغییر، ارزیابی اثر، نمونه‌سازی، تأیید مشتری و آزادسازی نسخه.
- [مدیریت قیف فروش B2B](knowledge/b2b-sales-pipeline-and-opportunity-management.md) — مراحل فرصت، نیازسنجی محصولات، پیش‌بینی و انتقال کامل سفارش به عملیات.

- [دفتر ریسک بازار و تجاری](knowledge/market-and-commercial-risk-register.md) — ثبت ریسک‌های مشتری، بازار، ارز، مواد، وصول، تأمین و صادرات.
- [پرونده احراز توانمندی چاپ و لمینت](knowledge/packaging-printing-and-lamination-capability-qualification.md) — تبدیل اشاره کلی به قابلیت چاپ/لمینت به ماتریس قابل اثبات فنی و تولیدی.
- [پرونده ورود به بازار صادراتی](knowledge/export-market-entry-and-country-dossier-template.md) — ارزیابی تقاضا، تعرفه، مقررات، لجستیک، طرف تجاری و اقتصاد معامله به تفکیک کشور.

- [برنامه توسعه حساب مشتریان کلیدی و مدیریت رابطه B2B](knowledge/key-account-and-customer-development-plan.md) — شناسنامه حساب، نقشه ذی‌نفعان، کشف نیاز چهار خانواده محصول، بازنگری رابطه و شاخص‌های پیشنهادی؛ چارچوب پیشنهادی و نه توصیف فرایند جاری.

- [راهنمای پذیرش مشتری جدید و آمادگی نخستین سفارش](knowledge/customer-onboarding-and-first-order-readiness-playbook.md) — دروازه‌های ثبت، نیازسنجی، امکان‌سنجی، نمونه، پیشنهاد، انتقال به تولید و مرور پس از تحویل؛ چارچوب پیشنهادی.

- [قالب برنامه‌ریزی و گزارش بازدید مشتری و جلسه فنی](knowledge/customer-visit-and-technical-meeting-report-template.md) — دستور جلسه، چک‌لیست مشاهده خطوط بسته‌بندی، تفکیک شواهد از فرضیه، ثبت نمونه و اقدام‌ها؛ قالب پیشنهادی.

- [راهنمای ارتباط با مشتری در شکایت و بازیابی خدمت](knowledge/customer-complaint-communication-and-service-recovery-playbook.md) — تأیید دریافت، طبقه‌بندی، مهار، ارتباط مرحله‌ای، گزینه‌های بازیابی و بستن پرونده؛ چارچوب پیشنهادی.

## بسته تکمیلی فروش، مشتری و عملیات — 2026-11-07

- [سیاست نمونه محصول و گردش تأیید مشتری](knowledge/sample-policy-and-approval-workflow.md) — ثبت، هزینه، آماده‌سازی، ارزیابی و تأیید نمونه؛ چارچوب پیشنهادی.
- [راهنمای بازبینی قرارداد B2B و ثبت تعهدات](knowledge/b2b-contract-review-and-obligation-register.md) — کنترل بندها، تعهدات، تصویب، تمدید و انقضا؛ نیازمند تطبیق حقوقی.
- [کنترل قیمت‌گذاری، تخفیف و استثناهای تجاری](knowledge/commercial-discount-and-pricing-exception-control.md) — مبانی هزینه، اختیار تخفیف، استثنا و پایش حاشیه؛ بدون فرض نرخ یا اختیار جاری.
- [چارچوب هماهنگی فروش، عملیات و برنامه‌ریزی تولید (S&OP)](knowledge/sales-production-operations-planning-sop.md) — چرخه پیشنهادی تقاضا، ظرفیت، مواد، مالی و تصمیم‌های برنامه‌ریزی.
- [چارچوب SLA خدمات مشتری و ارجاع](knowledge/customer-service-sla-and-escalation-framework.md) — طبقه‌بندی درخواست، مالکیت، زمان پاسخ و ارجاع؛ زمان‌ها نیازمند تصویب.
- [برنامه حفظ مشتری و مدیریت ریسک ریزش](knowledge/customer-retention-and-churn-risk-plan.md) — نشانه‌های ریسک، برنامه حفظ و شاخص‌های پیشنهادی.
- [چارچوب هوشمندی بازار و پایش رقبا](knowledge/market-intelligence-and-competitor-monitoring.md) — منابع عمومی، دفتر شواهد، قواعد مقایسه و گزارش بازار.
- [دروازه‌های معرفی محصول و تجاری‌سازی](knowledge/product-launch-and-commercialization-gate.md) — فرصت، تعریف، امکان‌سنجی، نمونه، آمادگی عرضه و بازبینی.
- [گردش کار محتوا، سرنخ و تحویل به فروش](knowledge/marketing-content-and-lead-handoff-workflow.md) — کنترل ادعا، ثبت سرنخ، تحویل و سنجش تبدیل.
- [قالب جلسه کسب‌وکار و دفتر تصمیم](knowledge/business-meeting-and-decision-log.md) — دستور جلسه، ثبت تصمیم، مالک اقدام و پیگیری.

## بسته تکمیلی کنترل سفارش، تولید، انبار و گزارش — 2026-11-07

- [کنترل اصلاح و لغو سفارش مشتری](knowledge/customer-order-amendment-and-cancellation-control.md) — ارزیابی اثر بر تولید، مواد، مالی، قرارداد و نسخه سفارش.
- [حاکمیت اطلاعات پایه مشتری و حساب](knowledge/customer-master-data-and-account-governance.md) — ایجاد/تغییر حساب، کنترل داده حساس، دسترسی و کیفیت داده.
- [کنترل طرح چاپ، فایل گرافیکی و تأیید نمونه چاپ](knowledge/packaging-artwork-and-print-approval-control.md) — نسخه فایل، پیش‌ازچاپ، تأیید مشتری و جلوگیری از مصرف طرح منسوخ.
- [کنترل آماده‌سازی ارسال، بارگیری و اثبات تحویل](knowledge/dispatch-loading-and-proof-of-delivery-control.md) — تطبیق سفارش، آزادسازی، بارگیری، اسناد و مدرک تحویل.
- [شمارش ادواری انبار و تطبیق موجودی](knowledge/warehouse-cycle-count-and-stock-reconciliation.md) — شمارش مستقل، تحلیل اختلاف و تصویب تعدیل موجودی.
- [مدیریت موجودی کم‌گردش، راکد و منسوخ](knowledge/slow-moving-and-obsolete-inventory-management.md) — شناسایی، تعیین تکلیف و کنترل اقلام مشتری‌محور.
- [کنترل دستور تولید، مسیر ساخت و برگه همراه بچ](knowledge/production-order-traveler-and-routing-control.md) — نسخه مشخصات، مسیر، مواد، ثبت اجرا و آزادسازی.
- [تثبیت برنامه تولید و کنترل تغییرات برنامه](knowledge/production-schedule-freeze-and-change-control.md) — نسخه برنامه، افق تثبیت و ارزیابی اثر تغییرات.
- [آزادسازی محصول نهایی و کنترل برچسب مشتری](knowledge/finished-goods-release-and-customer-specific-label-control.md) — وضعیت کیفیت، برچسب نسخه‌دار و انتقال به ارسال.
- [فرهنگ‌نامه KPI و حاکمیت گزارش مدیریتی](knowledge/business-kpi-dictionary-and-reporting-governance.md) — تعریف، منبع، مالک، کنترل کیفیت داده و نسخه شاخص‌ها.

## بسته تکمیلی مواد، فرایند، کیفیت و ظرفیت — 2026-11-07

- [بازرسی ورودی مواد اولیه و قرنطینه](knowledge/raw-material-incoming-inspection-and-quarantine.md) — کنترل رسید، نمونه‌برداری، وضعیت‌گذاری و تعیین تکلیف مواد.
- [کنترل جایگزینی مواد اولیه و تأیید مواد جایگزین](knowledge/material-substitution-and-alternative-approval.md) — ارزیابی فنی، تولیدی، کیفیتی و تجاری پیش از تغییر ماده.
- [کنترل پنجره پارامتر فرایند و دستور ساخت](knowledge/process-parameter-window-and-recipe-control.md) — دستور نسخه‌دار، ثبت مقدار واقعی و واکنش به انحراف.
- [ثبت تجهیزات اندازه‌گیری، کالیبراسیون و صحه‌گذاری](knowledge/measurement-equipment-calibration-and-verification-register.md) — شناسنامه ابزار، برنامه کالیبراسیون و ارزیابی اثر نتایج نامعتبر.
- [نظافت، تعویض محصول و پاک‌سازی خط پیش از شروع](knowledge/production-cleaning-changeover-and-line-clearance.md) — جلوگیری از اختلاط مواد، رنگ، طرح و سفارش.
- [تفکیک ضایعات تولید و تطبیق مصرف مواد](knowledge/production-scrap-segregation-and-material-reconciliation.md) — طبقه‌بندی، تراز مواد و ضوابط بازگشت به فرایند.
- [نگهداری نمونه شاهد و کتابخانه نمونه مرجع](knowledge/production-sample-retention-and-reference-library.md) — شناسه‌گذاری، نگهداری، برداشت و پایان دوره نمونه.
- [انتقال الزامات کیفیت به سفارش خرید تأمین‌کننده](knowledge/supplier-purchase-order-quality-flowdown.md) — مشخصات نسخه‌دار، مدارک، قابلیت ردیابی و اعلام تغییر.
- [آمادگی برای ممیزی و ارزیابی تأمین‌کننده توسط مشتری](knowledge/customer-audit-and-qualification-visit-readiness.md) — آماده‌سازی شواهد، پاسخ‌گویی و پیگیری یافته‌ها.
- [اعتبارسنجی ظرفیت تولید و تحلیل گلوگاه](knowledge/production-capacity-validation-and-bottleneck-study.md) — تفکیک ظرفیت اسمی، عملیاتی و قابل تعهد بر پایه داده.

## Additional operational governance documents

- `knowledge/safety-incident-and-near-miss-management.md` — incident and near-miss reporting, investigation, and corrective action.
- `knowledge/contractor-management-and-site-access.md` — contractor qualification, induction, supervision, and closeout.
- `knowledge/permit-to-work-and-energy-isolation-loto.md` — hazardous-work permits and lockout/tagout framework.
- `knowledge/machinery-risk-assessment-and-guarding-register.md` — machinery hazard assessment and safeguarding register.
- `knowledge/emergency-response-fire-and-evacuation-plan.md` — emergency preparedness, fire response, and evacuation framework.
- `knowledge/waste-segregation-and-authorized-disposal-control.md` — waste classification, segregation, traceability, and disposal.
- `knowledge/water-use-and-wastewater-control-register.md` — water balance, discharge controls, and monitoring register.
- `knowledge/chemical-inventory-sds-and-storage-control.md` — chemical inventory, SDS, compatibility, and storage controls.
- `knowledge/management-of-change-risk-assessment.md` — cross-functional review and authorization of operational changes.
- `knowledge/management-review-and-action-tracking.md` — management review inputs, decisions, and action effectiveness.

## Additional resilience, compliance, and information-governance documents

- `knowledge/it-backup-and-disaster-recovery-plan.md` — backup governance, recovery objectives, restore testing, and evidence.
- `knowledge/cybersecurity-incident-response-playbook.md` — cyber incident triage, containment, recovery, and lessons learned.
- `knowledge/privacy-and-personal-data-handling-standard.md` — personal-data minimization, access, retention, and incident handling.
- `knowledge/user-access-review-and-privileged-account-control.md` — account lifecycle, least privilege, privileged access, and revocation.
- `knowledge/website-content-and-domain-change-control.md` — controlled public-site changes with explicit live-site authorization boundary.
- `knowledge/customer-data-retention-and-record-disposal-schedule.md` — retention schedule design, legal holds, and secure disposal.
- `knowledge/supplier-business-continuity-and-disruption-response.md` — critical supplier dependencies and disruption playbook.
- `knowledge/product-regulatory-and-customer-compliance-matrix.md` — product/customer requirements mapped to documentary evidence.
- `knowledge/customer-technical-document-and-certificate-issuance-control.md` — controlled issuance of specifications, COAs, and declarations.
- `knowledge/operational-risk-register-and-escalation-framework.md` — common risk statements, treatment, ownership, and escalation.
- `knowledge/safety-incident-and-near-miss-management.md` — مدیریت حادثه و شبه‌حادثه
- `knowledge/contractor-management-and-site-access.md` — مدیریت پیمانکاران و دسترسی
- `knowledge/permit-to-work-and-lockout-tagout.md` — مجوز کار و LOTO
- `knowledge/machinery-risk-assessment-and-guarding.md` — ارزیابی ریسک ماشین‌آلات
- `knowledge/emergency-response-fire-and-evacuation.md` — واکنش اضطراری و تخلیه
- `knowledge/waste-management-and-authorized-disposal.md` — مدیریت پسماند
- `knowledge/water-use-and-wastewater-control.md` — پایش آب و پساب
- `knowledge/chemical-management-and-safety-data-sheets.md` — مواد شیمیایی و SDS
- `knowledge/management-of-change-risk-assessment.md` — مدیریت تغییر
- `knowledge/management-review-and-action-tracking.md` — بازنگری مدیریت
- `knowledge/occupational-health-surveillance-and-fitness.md` — پایش سلامت شغلی و تناسب با کار
- `knowledge/personal-protective-equipment-selection-and-control.md` — انتخاب و کنترل PPE
- `knowledge/workplace-noise-and-hearing-conservation.md` — ارزیابی صدا و حفاظت شنوایی
- `knowledge/ergonomics-and-manual-handling-risk-control.md` — ارگونومی و جابه‌جایی دستی بار
- `knowledge/food-contact-and-regulatory-claims-approval.md` — تأیید ادعاهای تماس غذایی و مقرراتی
- `knowledge/product-shelf-life-and-storage-validation.md` — اعتبارسنجی عمر نگهداری محصول
- `knowledge/product-packaging-labeling-and-traceability.md` — بسته‌بندی، برچسب و ردیابی
- `knowledge/complaint-response-and-customer-communication-sop.md` — پاسخ‌گویی به شکایت مشتری
- `knowledge/product-liability-insurance-and-contract-risk.md` — مسئولیت محصول و ریسک بیمه‌ای
- `knowledge/business-ethics-conflict-of-interest-and-gifts.md` — اخلاق کسب‌وکار و تعارض منافع


## بسته اسناد حاکمیت فناوری اطلاعات و امنیت سایبری (۳۰ سند)
- [مدیریت دارایی IT](knowledge/it-asset-inventory-and-lifecycle.md)
- [پشتیبان‌گیری و بازیابی](knowledge/backup-restore-and-recovery-testing.md)
- [مدیریت دسترسی کاربران](knowledge/user-access-provisioning-and-review.md)
- [پاسخ به رخداد امنیت و نشت داده](knowledge/security-incident-and-data-breach-response.md)
- [امنیت وردپرس و افزونه‌ها](knowledge/wordpress-website-security-and-plugin-governance.md)
- [کنترل تغییرات IT](knowledge/it-change-release-and-rollback-control.md)
- [حساب‌های ممتاز و MFA](knowledge/privileged-accounts-and-mfa-standard.md)
- [طبقه‌بندی اطلاعات و اشتراک امن](knowledge/information-classification-and-secure-sharing.md)
- [تداوم سرویس IT و بازیابی بحران](knowledge/it-business-continuity-and-disaster-recovery.md)
- [نگهداری، حذف و آرشیو داده](knowledge/data-retention-deletion-and-archive-policy.md)
- [امنیت شبکه و تفکیک دسترسی](knowledge/network-security-and-segmentation-baseline.md)
- [دسترسی راه دور و VPN](knowledge/remote-access-and-vpn-governance.md)
- [امنیت ایمیل و مقابله با فیشینگ](knowledge/email-domain-and-anti-phishing-controls.md)
- [امنیت نقاط پایانی](knowledge/endpoint-security-and-malware-protection.md)
- [مدیریت آسیب‌پذیری و وصله](knowledge/vulnerability-and-patch-management.md)
- [حاکمیت خدمات ابری و SaaS](knowledge/cloud-saas-and-third-party-service-governance.md)
- [ارزیابی امنیتی تأمین‌کنندگان IT](knowledge/vendor-it-security-assessment.md)
- [مخزن کد و مدیریت اسرار](knowledge/source-code-repository-and-secret-management.md)
- [امنیت پایگاه داده](knowledge/database-security-and-access-governance.md)
- [درخواست‌های حریم خصوصی](knowledge/privacy-data-subject-request-handling.md)
- [کیفیت داده و داده مرجع](knowledge/data-quality-and-master-data-governance.md)
- [ثبت رویداد و پایش](knowledge/system-logging-monitoring-and-alerting.md)
- [دسترس‌پذیری و کارایی وب‌سایت](knowledge/website-availability-and-performance-management.md)
- [مدیریت دامنه، DNS و TLS](knowledge/domain-dns-and-tls-certificate-management.md)
- [خرید IT و مجوز نرم‌افزار](knowledge/it-procurement-and-software-license-compliance.md)
- [امنیت دستگاه همراه و رسانه](knowledge/mobile-device-and-removable-media-security.md)
- [میز خدمت IT](knowledge/it-service-desk-request-and-escalation.md)
- [نقش‌ها و تفکیک وظایف IT](knowledge/it-roles-responsibilities-and-separation-of-duties.md)
- [آموزش امنیت سایبری](knowledge/cybersecurity-awareness-and-phishing-training.md)
- [دفتر ریسک IT](knowledge/it-risk-register-and-control-exceptions.md)
- [ممیزی IT و آزمون کنترل‌ها](knowledge/it-audit-evidence-and-control-testing.md)
- [فناوری منسوخ و پایان پشتیبانی](knowledge/technology-obsolescence-and-end-of-life-plan.md)
- [پذیرش پروژه IT و معماری](knowledge/it-project-intake-and-technology-architecture-review.md)
- [شاخص‌های فناوری و مرور خدمات](knowledge/technology-kpi-and-service-review-dashboard.md)
- [ظرفیت و تقاضای IT](knowledge/it-capacity-and-demand-planning.md)
- [مدیریت پیکربندی IT](knowledge/it-configuration-and-baseline-management.md)
- [رسانه پشتیبان و کلید رمزنگاری](knowledge/it-backup-media-and-encryption-key-management.md)
- [دسترسی پیمانکار و پشتیبانی راه دور](knowledge/third-party-access-and-remote-support-control.md)
- [توسعه امن و بازبینی کد](knowledge/software-development-secure-coding-and-review.md)
- [خروج دارایی و پاک‌سازی امن](knowledge/it-asset-disposal-and-secure-sanitization.md)


## بسته ۳۰ سندی مهندسی محصول، اعتبارسنجی و انطباق فنی
- [product design input and requirements review](knowledge/product-design-input-and-requirements-review.md)
- [product design verification and validation](knowledge/product-design-verification-and-validation.md)
- [technical specification master and revision control](knowledge/technical-specification-master-and-revision-control.md)
- [polymer resin grade qualification](knowledge/polymer-resin-grade-qualification.md)
- [additive masterbatch and colorant qualification](knowledge/additive-masterbatch-and-colorant-qualification.md)
- [formulation recipe confidentiality and access](knowledge/formulation-recipe-confidentiality-and-access.md)
- [packaging product compatibility assessment](knowledge/packaging-product-compatibility-assessment.md)
- [print color management and approval](knowledge/print-color-management-and-approval.md)
- [artwork barcode and variable data verification](knowledge/artwork-barcode-and-variable-data-verification.md)
- [lamination bond strength validation](knowledge/lamination-bond-strength-validation.md)
- [heat seal strength and leak integrity validation](knowledge/heat-seal-strength-and-leak-integrity-validation.md)
- [dimensional tolerance and measurement plan](knowledge/dimensional-tolerance-and-measurement-plan.md)
- [test method development and validation](knowledge/test-method-development-and-validation.md)
- [laboratory sample identification and chain of custody](knowledge/laboratory-sample-identification-and-chain-of-custody.md)
- [external testing laboratory qualification](knowledge/external-testing-laboratory-qualification.md)
- [measurement system analysis and gauge r and r](knowledge/measurement-system-analysis-and-gauge-r-and-r.md)
- [statistical process control chart selection](knowledge/statistical-process-control-chart-selection.md)
- [process capability study and interpretation](knowledge/process-capability-study-and-interpretation.md)
- [first article inspection and approval](knowledge/first-article-inspection-and-approval.md)
- [production line trial protocol](knowledge/production-line-trial-protocol.md)
- [pilot production and commercial readiness gate](knowledge/pilot-production-and-commercial-readiness-gate.md)
- [engineering to production technology transfer](knowledge/engineering-to-production-technology-transfer.md)
- [product deviation and temporary concession control](knowledge/product-deviation-and-temporary-concession-control.md)
- [customer technical data sheet authoring and approval](knowledge/customer-technical-data-sheet-authoring-and-approval.md)
- [safety data sheet and chemical hazard information control](knowledge/safety-data-sheet-and-chemical-hazard-information-control.md)
- [regulatory market access and product compliance matrix](knowledge/regulatory-market-access-and-product-compliance-matrix.md)
- [restricted substances and material declarations](knowledge/restricted-substances-and-material-declarations.md)
- [recycled content and circularity claim substantiation](knowledge/recycled-content-and-circularity-claim-substantiation.md)
- [environmental product claims review and evidence](knowledge/environmental-product-claims-review-and-evidence.md)
- [product performance claim evidence dossier](knowledge/product-performance-claim-evidence-dossier.md)

## بسته دانش توسعه سازمانی، منابع انسانی و راهبرد

### منابع انسانی و روابط کار
- [workforce-planning-and-headcount-governance](knowledge/workforce-planning-and-headcount-governance.md)
- [job-analysis-and-role-description-standard](knowledge/job-analysis-and-role-description-standard.md)
- [competency-framework-and-skills-matrix](knowledge/competency-framework-and-skills-matrix.md)
- [training-needs-analysis-and-annual-plan](knowledge/training-needs-analysis-and-annual-plan.md)
- [employee-onboarding-and-probation-review](knowledge/employee-onboarding-and-probation-review.md)
- [employee-performance-management-cycle](knowledge/employee-performance-management-cycle.md)
- [employee-feedback-and-engagement-listening](knowledge/employee-feedback-and-engagement-listening.md)
- [internal-communication-and-management-cascade](knowledge/internal-communication-and-management-cascade.md)
- [employee-recognition-and-reward-governance](knowledge/employee-recognition-and-reward-governance.md)
- [employee-grievance-and-workplace-conflict-resolution](knowledge/employee-grievance-and-workplace-conflict-resolution.md)
- [labor-relations-and-employment-compliance-register](knowledge/labor-relations-and-employment-compliance-register.md)
- [contractor-workforce-qualification-and-control](knowledge/contractor-workforce-qualification-and-control.md)
- [succession-planning-and-critical-role-coverage](knowledge/succession-planning-and-critical-role-coverage.md)
- [knowledge-transfer-and-expert-dependency-reduction](knowledge/knowledge-transfer-and-expert-dependency-reduction.md)
- [organizational-change-and-restructuring-governance](knowledge/organizational-change-and-restructuring-governance.md)
- [labor-productivity-and-workload-analysis](knowledge/labor-productivity-and-workload-analysis.md)
- [shift-pattern-and-fatigue-risk-management](knowledge/shift-pattern-and-fatigue-risk-management.md)
- [workplace-conduct-and-respectful-workplace-standard](knowledge/workplace-conduct-and-respectful-workplace-standard.md)
- [employee-wellbeing-and-workplace-support-framework](knowledge/employee-wellbeing-and-workplace-support-framework.md)
- [employee-exit-clearance-and-knowledge-recovery](knowledge/employee-exit-clearance-and-knowledge-recovery.md)

### مدیریت دانش، بهبود مستمر و راهبرد
- [organizational-knowledge-management-system](knowledge/organizational-knowledge-management-system.md)
- [documented-lessons-learned-and-after-action-review](knowledge/documented-lessons-learned-and-after-action-review.md)
- [continuous-improvement-idea-and-kaizen-governance](knowledge/continuous-improvement-idea-and-kaizen-governance.md)
- [strategic-planning-and-objective-cascade](knowledge/strategic-planning-and-objective-cascade.md)
- [management-objectives-and-key-results-review](knowledge/management-objectives-and-key-results-review.md)
- [portfolio-and-project-prioritization-framework](knowledge/portfolio-and-project-prioritization-framework.md)
- [project-charter-and-stage-gate-control](knowledge/project-charter-and-stage-gate-control.md)
- [capital-investment-post-completion-review](knowledge/capital-investment-post-completion-review.md)
- [business-model-and-value-proposition-review](knowledge/business-model-and-value-proposition-review.md)
- [management-decision-rights-and-delegation-framework](knowledge/management-decision-rights-and-delegation-framework.md)

این ۳۰ سند چارچوب‌های پیشنهادی‌اند؛ وجود فرایند، ساختار، مزایا یا سامانه متناظر در شرکت را اثبات نمی‌کنند و باید متناسب با قوانین و اختیارات مصوب بررسی شوند.

## بسته ۷۰ سندی تکمیل اطلاعات واقعی کارخانه، تولید، کیفیت و کسب‌وکار

این بسته عمدتاً **قالب جمع‌آوری و راستی‌آزمایی داده‌های داخلی** است، نه ادعای اینکه داده‌ها یا فرایندهای مندرج هم‌اکنون در شرکت وجود دارند. مقادیر باید از مدارک واقعی، اندازه‌گیری معتبر و صاحبان داده دریافت شوند.

### ثبت اطلاعات کارخانه و تجهیزات
- [plant-site-and-facility-master-register](knowledge/plant-site-and-facility-master-register.md)
- [production-line-technical-configuration-record](knowledge/production-line-technical-configuration-record.md)
- [production-machinery-and-equipment-asset-register](knowledge/production-machinery-and-equipment-asset-register.md)
- [equipment-nameplate-and-manual-evidence-index](knowledge/equipment-nameplate-and-manual-evidence-index.md)
- [plant-layout-and-material-flow-validation](knowledge/plant-layout-and-material-flow-validation.md)
- [utilities-capacity-and-consumption-baseline](knowledge/utilities-capacity-and-consumption-baseline.md)
- [equipment-criticality-and-spare-parts-classification](knowledge/equipment-criticality-and-spare-parts-classification.md)
- [equipment-commissioning-and-acceptance-dossier](knowledge/equipment-commissioning-and-acceptance-dossier.md)
- [facility-maintenance-and-inspection-calendar](knowledge/facility-maintenance-and-inspection-calendar.md)
- [plant-permits-and-statutory-inspection-register](knowledge/plant-permits-and-statutory-inspection-register.md)

### فرایند و سوابق تولید
- [extrusion-process-flow-and-operation-map](knowledge/extrusion-process-flow-and-operation-map.md)
- [product-family-process-routing-master](knowledge/product-family-process-routing-master.md)
- [production-recipe-and-machine-setting-capture](knowledge/production-recipe-and-machine-setting-capture.md)
- [production-startup-and-stabilization-record](knowledge/production-startup-and-stabilization-record.md)
- [production-changeover-time-and-loss-study](knowledge/production-changeover-time-and-loss-study.md)
- [production-order-consumption-and-output-reconciliation](knowledge/production-order-consumption-and-output-reconciliation.md)
- [film-roll-winding-and-roll-build-acceptance](knowledge/film-roll-winding-and-roll-build-acceptance.md)
- [production-line-speed-and-throughput-study](knowledge/production-line-speed-and-throughput-study.md)
- [production-downtime-event-coding-dictionary](knowledge/production-downtime-event-coding-dictionary.md)
- [production-order-traveler-and-batch-record-content](knowledge/production-order-traveler-and-batch-record-content.md)

### مواد اولیه و زنجیره تأمین فنی
- [polymer-resin-approved-grade-master](knowledge/polymer-resin-approved-grade-master.md)
- [raw-material-supplier-and-manufacturer-identity-map](knowledge/raw-material-supplier-and-manufacturer-identity-map.md)
- [raw-material-technical-data-sheet-library](knowledge/raw-material-technical-data-sheet-library.md)
- [raw-material-certificate-of-analysis-register](knowledge/raw-material-certificate-of-analysis-register.md)
- [raw-material-lot-traceability-and-consumption-link](knowledge/raw-material-lot-traceability-and-consumption-link.md)
- [polymer-additive-and-masterbatch-function-register](knowledge/polymer-additive-and-masterbatch-function-register.md)
- [recycled-material-source-and-content-verification](knowledge/recycled-material-source-and-content-verification.md)
- [raw-material-storage-condition-and-shelf-life-record](knowledge/raw-material-storage-condition-and-shelf-life-record.md)
- [incoming-material-sampling-and-test-plan](knowledge/incoming-material-sampling-and-test-plan.md)
- [raw-material-nonconformity-and-supplier-claim-dossier](knowledge/raw-material-nonconformity-and-supplier-claim-dossier.md)

### آزمون، کیفیت و مشخصات محصول
- [product-specification-parameter-and-tolerance-master](knowledge/product-specification-parameter-and-tolerance-master.md)
- [stretch-film-performance-test-data-register](knowledge/stretch-film-performance-test-data-register.md)
- [shrink-film-shrinkage-and-seal-test-register](knowledge/shrink-film-shrinkage-and-seal-test-register.md)
- [silage-film-wrap-and-field-performance-record](knowledge/silage-film-wrap-and-field-performance-record.md)
- [polyethylene-film-dimensional-and-optical-test-register](knowledge/polyethylene-film-dimensional-and-optical-test-register.md)
- [laboratory-equipment-and-method-capability-matrix](knowledge/laboratory-equipment-and-method-capability-matrix.md)
- [product-sample-retention-and-reference-library-index](knowledge/product-sample-retention-and-reference-library-index.md)
- [quality-control-plan-by-product-and-process-stage](knowledge/quality-control-plan-by-product-and-process-stage.md)
- [customer-product-approval-and-specification-signoff](knowledge/customer-product-approval-and-specification-signoff.md)
- [quality-test-result-review-and-release-decision](knowledge/quality-test-result-review-and-release-decision.md)

### ظرفیت و برنامه‌ریزی تولید
- [production-capacity-by-product-and-line-study](knowledge/production-capacity-by-product-and-line-study.md)
- [production-capacity-loss-tree-and-oee-baseline](knowledge/production-capacity-loss-tree-and-oee-baseline.md)
- [production-demand-and-capacity-scenario-model](knowledge/production-demand-and-capacity-scenario-model.md)
- [production-schedule-adherence-and-attainment-analysis](knowledge/production-schedule-adherence-and-attainment-analysis.md)
- [production-bottleneck-identification-and-validation](knowledge/production-bottleneck-identification-and-validation.md)
- [production-labor-and-machine-hour-cost-allocation](knowledge/production-labor-and-machine-hour-cost-allocation.md)
- [production-waste-yield-by-product-and-process-stage](knowledge/production-waste-yield-by-product-and-process-stage.md)
- [production-maintenance-window-and-capacity-impact-plan](knowledge/production-maintenance-window-and-capacity-impact-plan.md)
- [production-order-priority-and-finite-scheduling-inputs](knowledge/production-order-priority-and-finite-scheduling-inputs.md)
- [production-plan-variance-and-recovery-action-register](knowledge/production-plan-variance-and-recovery-action-register.md)

### مشتری، فروش و صادرات
- [customer-account-and-contact-master-data-audit](knowledge/customer-account-and-contact-master-data-audit.md)
- [customer-segmentation-and-industry-application-profile](knowledge/customer-segmentation-and-industry-application-profile.md)
- [customer-demand-forecast-and-confidence-register](knowledge/customer-demand-forecast-and-confidence-register.md)
- [customer-complaint-cost-and-commercial-impact-analysis](knowledge/customer-complaint-cost-and-commercial-impact-analysis.md)
- [customer-trial-to-contract-conversion-tracking](knowledge/customer-trial-to-contract-conversion-tracking.md)
- [quotation-win-loss-and-price-realization-analysis](knowledge/quotation-win-loss-and-price-realization-analysis.md)
- [customer-contract-volume-and-service-obligation-register](knowledge/customer-contract-volume-and-service-obligation-register.md)
- [export-shipment-document-and-customs-data-pack](knowledge/export-shipment-document-and-customs-data-pack.md)
- [export-country-market-access-and-customer-requirements](knowledge/export-country-market-access-and-customer-requirements.md)
- [sales-margin-and-customer-profitability-by-account](knowledge/sales-margin-and-customer-profitability-by-account.md)

### مالی، خرید و راستی‌آزمایی
- [product-standard-cost-and-bill-of-materials-validation](knowledge/product-standard-cost-and-bill-of-materials-validation.md)
- [actual-product-cost-variance-and-bridge-analysis](knowledge/actual-product-cost-variance-and-bridge-analysis.md)
- [procurement-spend-category-and-contract-register](knowledge/procurement-spend-category-and-contract-register.md)
- [supplier-lead-time-and-delivery-performance-scorecard](knowledge/supplier-lead-time-and-delivery-performance-scorecard.md)
- [supplier-price-index-and-material-cost-driver-monitor](knowledge/supplier-price-index-and-material-cost-driver-monitor.md)
- [cash-conversion-cycle-and-working-capital-data-pack](knowledge/cash-conversion-cycle-and-working-capital-data-pack.md)
- [customer-credit-limit-and-overdue-exposure-review](knowledge/customer-credit-limit-and-overdue-exposure-review.md)
- [insurance-coverage-and-asset-risk-schedule](knowledge/insurance-coverage-and-asset-risk-schedule.md)
- [management-data-source-and-reporting-reconciliation](knowledge/management-data-source-and-reporting-reconciliation.md)
- [company-fact-evidence-and-claim-verification-register](knowledge/company-fact-evidence-and-claim-verification-register.md)

## پرونده ۷۰گانه اطلاعات اصلی شرکت آکام‌پک

- [فهرست کامل ۷۰ پرونده اطلاعات اصلی شرکت](knowledge/company-core/README.md)
- این بسته بر هویت، سبد محصولات، مشخصات منتشرشده محصولات، اطلاعات عمومی تولید و کیفیت، صادرات، نمایشگاه‌ها و محتوای رسمی آکام‌پک متمرکز است.
- منابع این بسته محدود به وب‌سایت/وبلاگ رسمی آکام‌پک و اظهارات مدیر فروش مورد تأیید مالک است؛ منابع شرکت‌های دیگر وارد نشده‌اند.
- تعارض‌ها و ادعاهای نیازمند مدرک، از جمله تاریخچه شرکت، ظرفیت خطوط، ضخامت استرچ، رنگ سیلاژ و ارقام صادرات، به‌عنوان موارد نیازمند تأیید حفظ شده‌اند.

## آخرین تکمیل بانک دانش — 2026-11-08

- 11 پرونده تکمیلی درباره SQL تاریخی شرکت و محتوای سایت اصلی در `knowledge/company-core/` ثبت شد؛ فهرست آن‌ها در [نمایه پرونده‌های اطلاعات اصلی شرکت](knowledge/company-core/README.md) آمده است.
- دریافت مجدد فایل SQL در این نوبت محتوای خالی برگرداند؛ یافته‌های SQL همچنان بر گزارش ممیزی قبلی متکی‌اند و برای تحلیل تازه، نسخه امن و قابل‌خواندن یا export انتخابی لازم است.
- صفحات رسمی درباره ما، تماس، نمایشگاه، صفحه اصلی و صفحات محصول PE و شرینک بازبینی شدند. ضمانت ۶ماهه و ارقام تجاری/ظرفیت فقط به‌عنوان موارد اعلام‌شده در سایت ثبت شده‌اند.
- فقط منابع رسمی آکام‌پک و سوابق SQL خود مخزن استفاده شدند؛ سایت زنده تغییری نکرد.

## تکمیل بانک دانش آکام‌پک — 2026-11-08
- ده پرونده جدید درباره ادعاها و اطلاعات جاری صفحات رسمی شرکت در `knowledge/company-core/` ثبت شد؛ فهرست و لینک‌ها: [پرونده اطلاعات اصلی شرکت](knowledge/company-core/README.md).
- SQL موجود در مخزن یک snapshot تاریخی با اشاره به `new.akampack.com` است، نه دیتابیس جاری سایت اصلی. یافته‌های غیرحساس آن در گزارش ممیزی ثبت شده‌اند؛ داده‌های خصوصی و credentialها نباید استخراج یا منتشر شوند.
- در سایت اصلی، گارانتی کیفیت ۶ماهه و شرایط پرداخت توافقی/مرحله‌ای در FAQ اعلام شده‌اند؛ اختلاف ظرفیت PE و شماره تلفن صفحات همچنان باز است.

## بازبینی صفحات جاری محصولات — 2026-11-08
ده پرونده تکمیلی از صفحات رسمی استرچ، شرینک، PE و سیلاژ در [بانک دانش شرکت](knowledge/company-core/README.md) ثبت شد. موارد نیازمند تطبیق شامل ضخامت استرچ، رنگ‌های سیلاژ، ظرفیت مستقل سیلاژ و مرزبندی توضیحات عمومی PVC/POF با محصول PE شرینک است.

## تکمیل آرشیو رسمی وبلاگ و نمایشگاه — 2026-11-08
سه صفحه آرشیو وبلاگ و صفحه نمایشگاه بررسی و ده پرونده در [بانک دانش شرکت](knowledge/company-core/README.md) ثبت شد؛ شامل فهرست ۱۸ مقاله مشاهده‌شده و سوابق نمایشگاهی اعلام‌شده برای ۱۴۰۳ و ۱۴۰۴.

## ممیزی چندزبانگی سایت — 2026-11-08
نسخه انگلیسی و دو مسیر عربی بررسی شدند؛ ده پرونده درباره تفاوت منو، صفحات محصول و تماس در [بانک دانش شرکت](knowledge/company-core/README.md) ثبت شد. ساختار انگلیسی و فارسی یکسان نیست و وضعیت مسیرهای عربی هنوز نیازمند بررسی فنی است.

## تکمیل ممیزی SQL تاریخی — 2026-11-08
محتوای blob فایل SQL بازیابی و شمارش‌های جدول `won_posts` دوباره کنترل شد. ده سند تکمیلی درباره فهرست صفحات منتشرشده، نوع/وضعیت محتوا، تنظیم صفحه خانه/وبلاگ، metadata صفحه‌ساز، وضعیت امنیت مخزن و محدودیت رسانه‌ها در پوشه `knowledge/` اضافه شد. مرجع اصلی: [گزارش ممیزی دیتابیس](knowledge/wordpress-database-audit.md) و [چک‌لیست تکمیل ممیزی](knowledge/database-review-completion-checklist.md).

## تکمیل ممیزی صفحات اصلی چندزبانه — 2026-11-08
صفحه‌های ریشه فارسی، انگلیسی و عربی بازبینی شدند؛ ده پرونده درباره تفاوت سبد محصول، نام شرکت، اطلاعات تماس و لینک قدیمی CTA انگلیسی در [بانک دانش شرکت](knowledge/company-core/README.md) ثبت شد.

## URLهای مشاهده‌شده از سایت زنده — 2026-11-08
فهرست مسیرهای فارسی، انگلیسی و عربی که واقعاً مشاهده شده‌اند و مقصدهای مشکوک در [دفتر موجودی URL و نگاشت مهاجرت](knowledge/url-migration-inventory.md) ثبت شدند. Sitemapها از ابزار قابل دریافت نبودند؛ این فهرست هنوز crawl کامل نیست.

## تکمیل ممیزی عربی و تاریخچه نسخه قدیمی انگلیسی — 2026-11-08
زیرصفحه‌های عربی درباره ما و تماس از منوی سایت باز شدند؛ ده پرونده درباره ادعاهای عربی، اختلاف شماره‌های سربرگ/footer و روایت قدیمی تاریخچه انگلیسی در [بانک دانش شرکت](knowledge/company-core/README.md) ثبت شد.

## شواهد placeholder در SQL تاریخی — 2026-11-08
دو سند تکمیلی درباره اطلاعات تماس نمونه، متن‌های دمو و دو رکورد «صفحه اصلی» در [گزارش‌های دیتابیس](knowledge/database-review-completion-checklist.md) ثبت شد؛ محتوای این صفحات نباید بدون تطبیق با سایت زنده مهاجرت شود.

## تکمیل ممیزی صفحات محصول عربی — 2026-11-08
ده پرونده درباره صفحات استرچ و سیلاژ عربی، ادعاهای زیست‌تخریب‌پذیری/سلفون صنعتی و مرز انطباق غذایی/دارویی در [بانک دانش شرکت](knowledge/company-core/README.md) ثبت شد.

- [بازبینی محتوای صفحات منتشرشده در SQL تاریخی](knowledge/database-published-page-content-audit.md) — تشخیص متن‌های demo و placeholder در صفحات قدیمی و تفکیک آن‌ها از محتوای جاری آکام‌پک.
## مستندات دسته‌بندی‌شده

نقطه ورود رسمی مستندات پروژه از پوشه [داکیومنت](./داکیومنت/README.md) است. این پوشه دو بخش دارد: [اطلاعات شرکت](./داکیومنت/اطلاعات%20شرکت/README.md) و [اطلاعات کامل ساخت سایت و قوانینش](./داکیومنت/اطلاعات%20کامل%20ساخت%20سایت%20و%20قوانینش/README.md).
