# بایگانی work-today

این فایل نسخهٔ بایگانی‌شدهٔ یادداشت‌های قبلی work-today است. درخواست‌های اولیه، تصمیم‌های رابط کاربری، موارد فنی و یادداشت‌های اجرایی بدون حذف نگهداری شده‌اند. وضعیت جاری هر کار فقط در `Remaining work.md` تعیین می‌شود؛ موارد انجام‌شده و شواهد آزمون در فایل‌های تاریخچه همین پوشه ثبت می‌شوند.

---

سعی کن استایل های ادمین رو اضافاتشو پاک کنی و یواش یواش عمومی سازی کنی تمام قسمت های پنل شبیه هم بشن


صفحه ساز فقط در برگه و منو و فوتر باید هیجا نیاد و صفحه مقاله و برگه ام جدا کن که اونجا نره


تو صفحه اصلی هم که کاربر میبینه دیدم data-page-section-id رو به همه اضافه کردی این چیه؟ قار شد الکی کلاس و id اضافه نکنی


























ابزار سئو بالا بتونه متن و تصویر html رو هم بخونه و تحیل کنه و لینک هارو. و ابزار سئو بخش مقالات هم متن و تصویر و لینک و و مثل رنک مث و یواست چرخش کلمه کلیدی تو متن و همچیو عالی بررسی کنه
و اگه ایرادی داشت اون صفحه تو صفحه [http://localhost/akampack/admin/seo.php](http://localhost/akampack/admin/seo.php) به عنوان یه سفارش و ناقصی ارسال شه به گیتاب برای درست کردن چت جی پی تی.
حالا میتونه فقط تو صفحه [http://localhost/akampack/admin/seo.php](http://localhost/akampack/admin/seo.php) ثبت بشه و ایراداتشم مشخص باشه و صفحه سئو یه دکمه داشته باشه که وقتی زدم همه ایرادات یجا بره برای درست شدن


پس چرخه کار تا حدود زیادی داره مشخص میشه تو داکیومنت اصلی یعنی docs-cms هم بیار 
اول [http://localhost/akampack/admin/modules.php?module=content_studio](http://localhost/akampack/admin/modules.php?module=content_studio) با زدن دکمه شروع در ابتدا و بعد اون با زدن دکمه ثبت نهایی اولین مرحله سفارش مقاله به گیتاب هست 
که [http://localhost/akampack/admin/github.php](http://localhost/akampack/admin/github.php) میشه پیگیری کرد اگرم سفارش نرفته رو دکمه تلاش مجدد برای ارسال نا موفق ها زد
بعد اینکه چت جی پی تی مقاله هارو نوشت میاد تو /akampack/admin/modules.php?module=content_studio&tab=orders و من بعد اینکه عکس هارو گذاشتم و روی تکمل زدم نسخه مخصوص سایت میره تو پیشنویس در /akampack/admin/articles.php و بر اساس زمانبندی سایت روزی یدونه سر ساعت میره 
و نسخه سوشال /akampack/admin/modules.php?module=content_studio&tab=social میره تو صف و همزمان با مقاله سایت و زمانبندی سایت اینم ارسال میشه برای سوشال

حالا وقتی مقاله منتشر شد اگه سئو صفحه بررسی کرد و دید سئو نواقص داره و لینک های داخلی درست نیست یا میتونه بهتر باشه مثلا بعد 3 هفته مقاله مرتبطی ساخته میشه یا تو مقاله در مورد شریگ صحبت کرده که فعلا مقاله نداره و بعد 2 هفته که مقاله نوشته شد سئو اینو تشخیص بده و بگه میتونه تبدیل به لینک داخلی بشه و این تبدیل به یک سفارش بشه ولی فعلا داخل سایت هست
تو /akampack/admin/seo.php سفارشات داخلی سئو مشخص هستن و اگه روی دکمه ارسال همه سفارشات سئو من زدم همش بره برای گیتاب و درست کردن چت جی پی تی.
در مورد ترجمه همزمان با انتشار مقاله یا انتشار برگه این سفارشش باید ثبت بشه و بره برای گیتاب. اگه متنی تغییر کرد یا سئو صفحه تغییر کرد دوباره باید بره برای ترجمه - حالا اگه بشه فقط بخش های جدید بازترجمه مشن و جایگزاری بشن چه بهتر.

این کل چرخه ما شد که میتونی دقیق تو داکیومنت بیاری و خودتم بررسی کنی آیا این چرخه الان درسته اگه نیست درست کنی.




تو منو و فوتر بشه انتخاب کرد منو های آماده رو و گزینه منو پوششی داشته باشه که اگه تیک فعال بود مثل منو فعلی ما ترنسپرنت روی سکشن های پایین بیوفته
یا منو چسبان که پایین میاد

و اینکه در نظر داشته باش ظاهر همه صفحات و حتی نوشته مثل برگه ها بشه یعنی اون نوار بیاد بالا<div class="page-workbar">
<div class="page-intro">
<div class="page-intro-copy">
<h1><input id="page-title-input" name="title" maxlength="360" required="" value="آکامپک" placeholder="نام برگه را وارد کنید" aria-label="نام برگه"></h1>
</div>
<div class="page-slug-area" data-page-slug="">
<div class="page-slug-line">
<code class="page-slug-value" data-page-slug-value="" dir="ltr" hidden="">aaaaaa</code>
<div class="page-slug-tool">
<button type="button" class="page-slug-edit" data-page-slug-edit="" aria-expanded="false">ویرایش آدرس</button>
<div class="page-slug-popover" data-page-slug-popover="" hidden="">
<input id="page-slug-input" name="slug" maxlength="190" autocapitalize="off" spellcheck="false" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" dir="ltr" value="aaaaaa">
</div>
</div>
<a class="page-tool-icon page-slug-view" href="/akampack/page/aaaaaa/" target="_blank" rel="noopener" aria-label="مشاهده برگه" title="مشاهده برگه"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-7 9.5-7 9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7Z"></path><circle cx="12" cy="12" r="3"></circle></svg></a></div>
</div>
</div>
<div class="page-workbar-tools">
<div class="page-workbar-actions"><button class="page-draft" type="submit" name="target_status" value="draft">پیش‌نویس</button><button class="primary page-publish" type="submit" name="target_status" value="published">بروزرسانی</button></div>
<div class="page-workbar-main">
<span class="page-workbar-divider" aria-hidden="true"></span>

<details class="page-tool">
<summary class="page-tool-icon page-seo-trigger" aria-label="تنظیمات سئو" title="سئو"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 4.2 4.2"></path></svg></summary>
<div class="page-tool-popover page-seo-popover">
<div class="seo-panel-heading"><strong>تنظیمات سئو</strong><span class="seo-status is-medium" data-seo-status="">متوسط</span></div>
<div class="seo-score-grid"><div class="seo-score-card"><span>امتیاز سئو</span><strong data-seo-score="">۶۳</strong><small>از ۱۰۰</small></div><div class="seo-score-card readability"><span>خوانایی محتوا</span><strong data-readability-score="">۸۸</strong><small>از ۱۰۰</small></div></div>
<div class="seo-progress"><span data-seo-progress="" style="width: 63%;"></span></div>
<p class="seo-hint" data-seo-hint="">10 مورد نیازمند بررسی است؛ امتیاز بر اساس معیارهای قابل‌اندازه‌گیری همین محتوا محاسبه شده است.</p>
<div class="seo-findings" data-seo-findings="" aria-live="polite"><p class="seo-findings-summary">متن: ۶۳۸ واژه · تصویر: ۴۲ · لینک: ۱۵ · لینک داخلی: ۱۵ · تکرار عبارت کلیدی: ۰ (0.00٪)</p><article class="seo-finding is-high"><strong>کلمه کلیدی اصلی تعیین نشده است.</strong><p>یک عبارت مشخص و مرتبط با هدف جست‌وجوی این محتوا انتخاب کنید.</p></article><article class="seo-finding is-high"><strong>عنوان سئو خالی است.</strong><p>عنوان یکتا و توصیفی برای نتایج جست‌وجو بنویسید.</p></article><article class="seo-finding is-medium"><strong>طول عنوان سئو خارج از محدوده پیشنهادی است.</strong><p>طول مناسب معمولاً حدود ۳۰ تا ۶۰ نویسه است.</p></article><article class="seo-finding is-high"><strong>توضیح متا نوشته نشده است.</strong><p>توضیحی روشن و ترغیب‌کننده درباره محتوای همین صفحه بنویسید.</p></article><article class="seo-finding is-medium"><strong>طول توضیح متا مناسب نیست.</strong><p>توضیح متا را معمولاً در محدوده ۱۲۰ تا ۱۶۰ نویسه نگه دارید.</p></article><article class="seo-finding is-low"><strong>عنوان سئو با عنوان محتوا هم‌راستا نیست.</strong><p>موضوع و عبارت اصلی عنوان محتوا را در عنوان سئو حفظ کنید.</p></article><article class="seo-finding is-medium"><strong>ساختار H1 باید دقیقاً یک عنوان اصلی داشته باشد.</strong><p>یک H1 روشن و مرتبط با موضوع صفحه در نظر بگیرید.</p></article><article class="seo-finding is-medium"><strong>لینک بدون مقصد یا متن قابل‌فهم وجود دارد.</strong><p>برای هر لینک مقصد معتبر و متن پیوند توصیفی تعیین کنید.</p></article><article class="seo-finding is-low"><strong>تعداد جمله‌های طولانی زیاد است.</strong><p>جمله‌های بسیار طولانی را به چند جمله کوتاه‌تر و روشن‌تر تقسیم کنید.</p></article><article class="seo-finding is-low"><strong>ارتباط بین جمله‌ها می‌تواند روان‌تر باشد.</strong><p>در صورت نیاز از واژه‌های پیونددهنده طبیعی مانند «همچنین»، «بنابراین» و «با این حال» استفاده کنید.</p></article><button type="button" class="seo-audit-save">ثبت ایرادها در مدیریت سئو</button><p class="seo-findings-summary" role="status"></p></div>
<label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value=""></label>
<label class="field">عنوان سئو<input name="seo_title" maxlength="360" value=""></label>
<label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"></textarea></label>
</div>
</details>
<details class="page-tool">
<summary class="page-tool-icon" aria-label="تصویر شاخص" title="تصویر شاخص">▧</summary>
<div class="page-tool-popover page-image-popover">
<section class="featured-image-field" data-featured-image="" aria-label="تصویر شاخص">
<div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویر معرفی برگه و اشتراک‌گذاری آن</span></div>
<div class="featured-image-control">
<button type="button" class="featured-image-preview" data-featured-image-preview="" aria-label="انتخاب تصویر شاخص"><span class="featured-image-add">+</span></button>
<button type="button" class="featured-image-remove" data-featured-image-remove="" aria-label="حذف تصویر شاخص" title="حذف تصویر" hidden=""><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m4 4v6m6-6v6"></path></svg></button>
</div>
</section>
</div>
</details>
<a class="page-tool-icon" href="/akampack/admin/pages.php" aria-label="بازگشت به برگه‌ها" title="بازگشت">←</a>
</div>
<div class="page-mode" role="group" aria-label="حالت ویرایش">
<button type="button" data-mode-visual="" aria-pressed="true">دیداری</button>
<button type="button" data-mode-code="" aria-pressed="false">کد HTML</button>
</div>
</div>
</div>

حالا تو منو و فوتر خیلیاشو نداریم مثلا سئو نداریم آدرس نداریم تصویر شاخص نداریم ولی اونا گزینه های دیگه ای دارن مثل منو پوششی انتخاب فوتر یا انتخاب منو . منو چسبان - منو پوششی



صفحه مقاله هم دقیقا مثل برگه هست فقط دیگه صفحه ساز نداره حتی html و دیداری هم داره ولی فرقش اینه بخش دیداری مثل دیداری وردپرس هست که انتخاب تگ h1 و.. یا رنگ متن و لینک و یه ادیتور مثل وردپرس 

ولی ظاهر و کادر صفحه تو برگه و نوشته و فوتر و منو همه مثل هم هست.

در ضمن فوتر و منو هم مثل برگه صفحه ساز دارن



وقتی رو گالری میزنیم یا رو ایکون میزنیم تصویر یا ایکون فعلی اگه از گالری انتخاب شده یا از کتابخانه ایکون تو بین آیکون ها یا تصاویر مشخص باشه و دورش یه بردر باشه معلوم باشه

تو انتخاب چنتایی هم مثلا اگه 5 تا هست اگه رو تصویری که انتخاب هست دوباره زدیم از گالری حذف شه نه اینکه حتما اون گالری باید یه تعداد مشخصی داشته باشه میتونه تغییر کنه



یه کار مهم مستقل کردن بخش هاست یعنی الکی کد جاهای دیگه اجرا نشه . مثلا غیر منو و فوتر تمام سکشن ها استایلشون یا جاوااسکریپتشون فقط تو برگانه ها کاربرد داره چرا تو مقالات الکی این استایل ها بیان .

برای همین بنظرم style.css و اسکریپت js کد های سرتاسری توشون باشه و کد سکشن های برگه ها تو page.css بیاد فقط




صفحه این ارور میاد
در حال حاضر نمایش سایت ممکن نیست. لطفاً بعداً دوباره تلاش کنید.



و کارهایی که نیاز داره به تست رو بریز تو Remaining work و کارهای باقیمونده رو هم بریز توش تا بعد تموم کنیم





## ممیزی بسته‌های سفارش ChatGPT — ۱۴۰۵/۱۰/۰۱

بررسی مسیر سفارش‌های `content_studio`، `seo`، `multilingual` و `google_reports` انجام شد. سرویس مرکزی اکنون مسیر راهنمای اختصاصی هر ماژول را در `task.instructions` سفارش درج می‌کند و `brand_reference` را هم در ریشه بسته و هم در `task.brand_reference` قرار می‌دهد. برای Content Studio مسیر راهنمای چرخه دسته‌ای، قواعد نگارش و فهرست دانش موضوعی برند معرفی می‌شود؛ برای SEO قراردادهای سفارش/تحویل؛ برای ترجمه راهنمای چندزبانه، schemaها و راهنمای زبان برند؛ و برای گزارش گوگل راهنمای تحلیل GA4/GSC، راهنمای تحلیل مدیریتی و schemaها معرفی می‌شوند. schema سفارش Google Reports نیز با وجود `brand_reference` در ریشه هماهنگ شد. ارجاع نادرست راهنمای Google Reports به مسیر ناموجود `akampack/modules/google_reports/CHATGPT_WORKFLOW.md` اصلاح شد و مسیر واقعی آن در `docs-cms/.../modules/google_reports/` ثبت شد.

این مرحله ممیزی/اصلاح قرارداد ارجاع مستندات است؛ هنوز ساخت سفارش واقعی در XAMPP، اعتبارسنجی schema با PHP، بررسی دسترسی اتصال ChatGPT به همه مسیرهای معرفی‌شده و اجرای چرخه کامل دریافت/تحویل انجام نشده است.


تکمیل ممیزی سفارش‌ها: علاوه بر مسیر سفارش‌های آینده، پنج سفارش pending مقاله (`content-studio-1` تا `content-studio-5`) و چهار سفارش pending گوگل (`google-reports-1` تا `google-reports-4`) با حفظ شناسه‌ها و payload اصلی به‌روزرسانی شدند؛ اکنون هر ۹ سفارش هم `brand_reference` در ریشه و task دارند و هم مسیر مستندات اختصاصی خود را در `task.instructions` معرفی می‌کنند. مسیرهای معرفی‌شده از GitHub دوباره fetch شدند و وجودشان تأیید شد. تست ساختاری Google Reports برای schema ریشه/task نیز تقویت شد. اجرای workflow مربوط به commit تست قبلی با failure و `steps=[]` برگشت؛ علت از داده‌های job مشخص نیست و هیچ تستی PASS اعلام نمی‌شود.


اصلاح قرارداد schema و ورودی‌های محلی سفارش: در schema مقاله و Google Reports، الگوی `order_id` با شناسه خوانای جایگاه و الگوی `internal_order_id` با شناسه یکتای چرخه همسان شد؛ قبلاً این دو با خروجی واقعی سرویس مرکزی تعارض داشتند. schema مقاله اکنون `task.brand_reference` را مجاز می‌داند و تست‌های هر دو ماژول برای این قرارداد و شناسه‌ها گسترش یافت. برای SEO، Multilingual و Google Reports سه README مستقل در `akampack/order-chatgpt/<module>/README.md` ایجاد شد؛ README مقاله از قبل موجود بود. سرویس مرکزی این نقطه‌های ورود محلی را نیز به فهرست مراجع سفارش اضافه می‌کند و چهار سفارش گوگل موجود هم به README محلی ارجاع می‌دهند.


یادداشت CI پس از افزودن READMEهای محلی و اصلاح schemaها: commit تست `6a6cce07e67b7d213a5896022c210cad6015536d` به runهای `50886155368` (job `157070220768`) و `50886155367` (job `157070220959`) رسید؛ هر دو `failure` با `steps=[]` و `runner_id=0` هستند. این نتیجه اجرای موفق تست‌ها را ثابت نمی‌کند و علت failure از metadata قابل تشخیص نیست. فایل‌های نهایی از main دوباره fetch شدند؛ ۹ سفارش موجود همچنان pending و شناسه‌ها/مسیرهایشان حفظ شده‌اند، هر ۹ سفارش هم root/task brand reference و ارجاع به README محلی و مراجع ماژول دارند.


## تکمیل مرحله قرارداد مستندات سفارش ChatGPT — ۱۴۰۵/۱۰/۰۱

در ادامه ممیزی، schemaهای چهار سفارش `content_studio`، `seo`، `multilingual` و `google_reports` هم‌راستا شدند: `brand_reference` اکنون در ریشه و درون `task` در هر چهار schema الزامی است؛ برای Content Studio نیز شناسه نمایشی slot از شناسه داخلی مستقل تعریف شده است و برای Google Reports الگوی request/order id با شناسه داخلی `gr-...` تفکیک شده است. تست SEO برای قرارداد مرجع برند گسترش یافت؛ برای Multilingual تست مستقل schema ایجاد شد؛ و `akampack/tests/module_contract_smoke.php` اکنون وجود ارجاع‌های ماژولی و قرارداد مرجع برند چهار schema را کنترل می‌کند. مسیرهای ۲۸ سند راهنمایی/قراردادیِ معرفی‌شده از GitHub دوباره fetch شدند و هیچ مسیر مفقودی در این فهرست دیده نشد.

CI آخرین تست PHP برای commit تست Multilingual با run `50886357406` ابتدا failure با `steps=[]` و `runner_id=0` داد؛ لاگ job هم 404/BlobNotFound بود. اجرای مجدد job با موفقیت درخواست شد و attempt دوم در آخرین بررسی `queued` بود؛ نتیجه نهایی هنوز نامعلوم است. تست PHP محلی و XAMPP اجرا نشده‌اند. مهم‌تر از وجود مسیر فایل‌ها، دسترسی واقعی عامل ChatGPT به اتصال GitHub و خواندن فایل‌های خصوصی هنوز باید end-to-end اثبات شود.


## وضعیت واقعی آمادگی داده‌های سفارش‌ها — ۱۴۰۵/۱۰/۰۱

- [ ] **P0 — آماده‌سازی داده‌های مرجع Content Studio در نصب واقعی:** در main، `akampack/order-chatgpt/content_studio/shared/content-registry.json` موجود است اما `initialized=false` دارد. سه فایل `topic-index.json`، `content-index.json` و `feedback-index.json` نیز در GitHub پیدا نشدند. بنابراین پنج سفارش مقاله از نظر راهنمای متنی و task reference کامل‌تر شده‌اند، اما هنوز داده ضدتکرار، inventory لینک داخلی و بازخوردهای لازم را ندارند و طبق قرارداد فعلی ChatGPT باید از تحویل ready خودداری کند. تابع `content_studio_publish_shared_indexes()` وجود دارد و پیش از ساخت هر سفارش جدید توسط `content_studio_create_order()` اجرا می‌شود؛ اما اجرای آن به DB واقعی نصب CMS نیاز دارد و در این مرحله اجرا نشده است. فایل‌های index را با داده ساختگی نسازید. در XAMPP چرخه همگام‌سازی/ساخت سفارش باید با DB واقعی اجرا شود و سپس وجود هر چهار فایل و `initialized=true` در registry کنترل شود.
- [ ] **P0 — تعیین تکلیف پنج سفارش مقاله pending:** پس از تولید واقعی indexها، هر پنج سفارش `content-studio-1` تا `content-studio-5` دوباره بررسی شوند. اگر indexها با payload فعلی سازگار و تازه‌اند، پردازش ادامه یابد؛ در غیر این صورت سفارش‌ها با مسیر رسمی retry/recreate و حفظ سابقه چرخه اصلاح شوند. تا آن زمان آن‌ها را آماده تولید/انتشار فرض نکن.
- [ ] **P1 — کیفیت داده چهار سفارش Google Reports:** هر چهار سفارش GA4 و GSC را با status `ok` دارند، اما همگی دارای collection warning هستند. نمونه‌ها شامل timeoutهای GA4، پاسخ HTTP 403 در برخی درخواست‌های Search Console، محدودیت سقف ردیف و خطای چند URL Inspection است؛ تعداد warningها در این چهار سفارش به‌ترتیب ۸، ۱۴، ۶ و ۸ است. راهنمای ChatGPT این محدودیت‌ها را پوشش می‌دهد و تحلیل جزئیِ داده‌های موفق مجاز است، اما هیچ‌کدام نباید گزارش کامل و بدون محدودیت معرفی شوند. در صورت نیاز به گزارش کامل‌تر، ابتدا مشکل ارتباط خروجی سرور CMS با Google و درخواست‌های ناموفق رفع و snapshot جدید جمع‌آوری شود.

یادداشت CI پس از تست‌های schema و ماژول: commit `6a6cce07e67b7d213a5896022c210cad6015536d` به run `50886155368` / job `157070220768` و run `50886155367` / job `157070220959` رسید؛ هر دو `failure` با `steps=[]` و `runner_id=0` هستند. این نتیجه نه PASS است و نه علت شکست را مشخص می‌کند. تست PHP واقعی و اجرای XAMPP همچنان باز است.


یادداشت CI آخرین گسترش assertionهای Content Studio: commit `20534cc857ce8b002b505f1dcb3af851a882fd7e` به run `50886686131` و job `157072053241` رسید؛ نتیجه `failure` با `steps=[]` و `runner_id=0` است. اجرای تست‌ها قابل اثبات نیست. commit بعدی Google Reports test (`af29ab5a89e315ed24f40cfb285e2de2c8a80e0e`) در خروجی فهرست runها اجرای جدیدی نشان نداد. هیچ‌یک از این وضعیت‌ها PASS محسوب نمی‌شود.


## تکمیل راهبری دانش برند در سفارش‌های ChatGPT — ۱۴۰۵/۱۰/۰۱

ممیزی مجدد نشان داد معرفی akampack/docs-brand/README.md و فقط knowledge/INDEX.md برای جهت‌دهی کامل کافی نیست؛ عامل باید علاوه بر نقطه شروع برند، نقشه و راهنمای بانک دانش و نقشه پرونده‌های شرکت و محصولات را نیز صریحاً در task دریافت کند تا بتواند به سند مرتبط هر مقاله برسد. در تابع مرکزی cms_order_chatgpt_module_reference_documents() این مسیرها به فهرست راهنمای هر چهار ماژول اضافه شد: COMPANY_KNOWLEDGE.md، knowledge/README.md، knowledge/company-core/README.md و knowledge/products/README.md. راهنمای زبان برند برای ماژول چندزبانه نیز در فهرست مرکزی باقی است.

تست akampack/tests/module_contract_smoke.php گسترش یافت تا وجود اسناد راهبری برند، ثبت آن‌ها در سرویس مرکزی، فهرست اختصاصی چهار ماژول و پوشش task در سفارش‌های موجود را بررسی کند. پنج سفارش مقاله و چهار سفارش Google Reports موجود مجدداً به‌روزرسانی شدند؛ هر ۹ سفارش همچنان pending هستند و در هر ۹ مورد مرجع برند در ریشه و task و پنج مسیر صریح برند در task.instructions تأیید شد. هیچ index مقاله یا داده ساختگی ایجاد نشد.

فهرست ۲۴ مسیر literal داخل تابع مرکزی با درخت main تطبیق داده شد و مسیر مفقودی نداشت. تست جدید هنوز نتیجه CI قابل مشاهده ندارد؛ آخرین جست‌وجوی workflow برای commit تست و آخرین سفارش، run جدیدی برنگرداند. تست PHP محلی، validator واقعی JSON Schema، XAMPP و دسترسی end-to-end عامل ChatGPT اجرا/اثبات نشده‌اند.


## اصلاح ترتیب انتشار indexهای Content Studio — ۱۴۰۵/۱۰/۰۱

در ممیزی تابع content_studio_publish_shared_indexes() مشخص شد content-registry با initialized=true پیش از انتشار feedback-index منتشر می‌شد. این فایل نقش نشانگر آماده‌بودن مجموعه داده‌های مشترک را دارد؛ بنابراین ترتیب قبلی می‌توانست برای مصرف‌کننده‌ای که سفارش‌های قبلی را بررسی می‌کند، وضعیت آماده را زودتر از تکمیل همه وابستگی‌ها نشان دهد.

ترتیب اصلاح شد: topic-index، سپس content-index، سپس feedback-index و در پایان content-registry. اگر هرکدام از سه index اول شکست بخورد، Registry جدید منتشر نمی‌شود. تست ماژول Content Studio نیز assertion صریحی برای تقدم انتشار feedback-index بر content-registry دریافت کرد.

فایل‌های lib.php و module_test.php از main دوباره fetch و SHA نهایی تأیید شد. اجرای تست PHP هنوز ممکن/قابل اثبات نشده؛ جست‌وجوی CI برای commit تست run جدیدی نشان نداد. در main همچنان فقط content-registry با initialized=false وجود دارد و سه index واقعی topic/content/feedback موجود نیستند؛ اجرای sync به DB نصب واقعی و XAMPP نیاز دارد.


## ممیزی انتقال مراجع به task سفارش — ۱۴۰۵/۱۰/۰۱

در ادامه بررسی Content Studio، مسیر واقعی بسته‌بندی سفارش در سرویس مرکزی بررسی شد. تابع cms_order_chatgpt_attach_brand_reference() فهرست اسناد اختصاصی ماژول را به task.instructions اضافه می‌کند و cms_order_chatgpt_queue_local_unlocked() همان دستور کامل را داخل package.task.instructions ذخیره و به outbox می‌نویسد؛ بنابراین مراجع صرفاً در کد تعریف نشده‌اند و مسیر انتقال آن‌ها به بسته سفارش نیز وجود دارد.

تست مرکزی akampack/tests/module_contract_smoke.php تقویت شد تا برای هر چهار ماژول مقاله، سئو، ترجمه و گزارش گوگل: تک‌تک مسیرهای تعریف‌شده در فهرست مرکزی را در سورس بررسی کند؛ وجود همه فایل‌های معرفی‌شده در مخزن را کنترل کند؛ اتصال فهرست مراجع به task.instructions و ذخیره آن در بسته صف‌شده را بررسی کند.

تمام ۴۵ ارجاع موجود در چهار فهرست (با احتساب تکرارهای عمدی اسناد برند بین ماژول‌ها) از main fetch شدند و وجودشان تأیید شد. شش سفارش معوق نمونه نیز بررسی شدند؛ سفارش‌های مقاله و گوگل دارای مراجع ماژولی، مرجع برند در root/task و وضعیت pending هستند.

تست هنوز اجرا نشده است. commit اولیه تست runهای failure با metadata ناکافی ساخت؛ پس از اصلاح delimiter بررسی مرز تابع در تست، commit 027c197a9e14036f7d80369f439418aa92b4492f دو workflow در وضعیت queued دارد. تا دریافت نتیجه نهایی، PASS اعلام نمی‌شود. دسترسی واقعی هویت ChatGPT به اتصال GitHub و خواندن فایل‌ها همچنان آزمون end-to-end جداگانه می‌خواهد.

## اصلاح نشانگر تکمیل سفارش‌های ChatGPT — ۱۴۰۵/۱۰/۰۱

در ممیزی چرخه دریافت/تحویل، تابع مشترک `cms_order_chatgpt_mark_completed()` بررسی شد. پس از ثبت وضعیت تکمیل محلی، مسیر فایل سفارش remote با متغیر تعریف‌نشده `$package` ساخته می‌شد؛ خطا داخل `catch` ثبت و پنهان می‌شد و نشانگر `queue_status=completed` در GitHub منتشر نمی‌شد. مسیر اکنون از آرایه سفارش به‌روزشده محلی یعنی `$local` resolve می‌شود؛ این آرایه شامل `remote_order_filename` سفارش‌های slot و شناسه داخلی است.

تست smoke مرکزی برای اطمینان از استفاده از `$local` و جلوگیری از بازگشت عبارت معیوب `$package` گسترش یافت. بررسی استاتیک کد انجام شد؛ اجرای PHP و آزمون زنده GitHub/XAMPP در این مرحله انجام نشده و باید جداگانه اجرا شود.

## همگام‌سازی فهرست بازخورد پس از ورود تحویل مقاله — ۱۴۰۵/۱۰/۰۱

در ممیزی مسیر `content_studio_import_delivery_unlocked()` مشخص شد پس از ذخیره مقاله‌های تحویل‌شده، فهرست topic و Registry تازه می‌شدند اما `feedback-index.json` برای مقاله‌های جدید/واردشده به‌روزرسانی نمی‌شد. این باعث می‌شد نمایه بازخورد از بانک مقاله عقب بماند. پس از ذخیره یا تأیید هویت فایل هر مقاله، اکنون `content_studio_feedback_sync_article($a,$articleFile)` فراخوانی می‌شود؛ این تابع با قفل اختصاصی feedback، فایل مقاله تازه را دوباره می‌خواند، رکورد بازخورد را به‌صورت upsert ثبت می‌کند و index را منتشر می‌کند. تست Content Studio نیز ترتیب sync بازخورد پیش از انتشار Registry تازه را کنترل می‌کند. بررسی استاتیک انجام شد؛ اجرای PHP و تست end-to-end هنوز انجام نشده است.

## تقویت آزمون بازیابی feedback-index — ۱۴۰۵/۱۰/۰۱

در بازبینی تکمیلی مشخص شد برداشت اولیه مبنی بر فراخوانی‌نشدن `content_studio_feedback_index_recover_pending()` درست نبود: این تابع در ابتدای اجرای worker فراخوانی می‌شود و خطای بازیابی را با ثبت deferred مدیریت می‌کند تا پردازش عادی صف متوقف نشود. تغییر موقت و زائدی که برای فراخوانی آن از داخل `content_studio_feedback_sync_article()` اعمال شده بود، بلافاصله حذف شد. به‌جای تغییر رفتار صحیح موجود، تست `module_test.php` تقویت شد تا ترتیب اجرای بازیابی پیش از شروع پردازش عادی صف و وجود مسیر defer را کنترل کند. این مرحله فقط بازبینی استاتیک است؛ اجرای PHP و CI موفق هنوز اثبات نشده است.

## اصلاح آزمون مالکیت پیش‌نویس CMS — ۱۴۰۵/۱۰/۰۱

در بازبینی مسیر `content_studio_create_cms_draft_unlocked()`، منطق فعلی مشخص کرد که پیش‌نویس فقط با تطابق `module`، `article_file`، `order_id` و SHA-256 محتوای مقاله قابل بازیابی است؛ اگر ثبت JSON پس از ایجاد رکورد SQL شکست بخورد، retry با همان نامک فقط در صورت تطابق کامل نشانگر مبدأ، پیش‌نویس موجود را به مقاله متصل می‌کند و در غیر این صورت متوقف می‌شود. در تست `module_test.php`، fixture نشانگر مبدأ فاقد `article_hash` بود و بنابراین با قرارداد واقعی تابع ناسازگار بود. fixture اکنون هش واقعی `content_studio_article_source_hash()` را می‌سازد و آزمون رد هش ناسازگار نیز افزوده شد. تغییر منطق تولید پیش‌نویس لازم تشخیص داده نشد؛ تست اجرایی PHP و سناریوی SQL/XAMPP همچنان انجام‌نشده‌اند.

## آزمون یکتایی نامک بر اساس نوع محتوا — ۱۴۰۵/۱۰/۰۱

در migration `007_create_content_items.sql` قید `UNIQUE(content_type, slug)` وجود دارد؛ بنابراین نامک در محدوده هر نوع محتوا یکتا است، نه در کل سایت. مسیر ساخت پیش‌نویس Content Studio نیز برخورد نامک را با جست‌وجوی نوع `article` بررسی می‌کند و بازیابی رکورد موجود را به تطبیق نشانگر مبدأ و هش منبع محدود می‌کند. تست یکپارچه `content_repository_test.php` اکنون دو حالت را پوشش می‌دهد: ساخت مقاله دوم با نامک مقاله موجود باید رد شود و فایل JSON خصوصیِ تراکنش ناموفق پاک شود؛ استفاده از نامک یکسان برای یک `page` و یک `article` باید مجاز بماند. این تغییر فقط تست است؛ اجرای SQLite/PHP واقعی و تست CMS روی MySQL/XAMPP در این مرحله اجرا نشده است.

## هم‌قفل‌سازی ورود تحویل با تغییرات مقاله — ۱۴۰۵/۱۰/۰۱

در ممیزی رقابت هم‌زمان مشخص شد `content_studio_import_delivery()` فقط قفل `topic-index` را می‌گرفت، اما حذف/ویرایش/تکمیل مقاله و Worker از قفل مشترک `.queue-worker.lock` استفاده می‌کنند. این جدایی می‌توانست هنگام retry تحویل و هم‌زمانی با تغییر یک فایل مقاله، بررسی هویت فایل و تغییرات مقاله را از هم جدا کند. wrapper ورود تحویل اکنون ابتدا `content_studio_queue_control_lock()` و سپس `content_studio_topic_index_lock()` را می‌گیرد و در `finally` به ترتیب معکوس آزاد می‌کند. ترتیب queue سپس topic با مسیرهای تغییر مقاله که در حین عملیات topic index را نیز به‌روزرسانی می‌کنند سازگار است و از قفل‌گیری معکوس جلوگیری می‌کند. تست ماژول اکنون ترتیب اخذ و آزادسازی هر دو قفل را کنترل می‌کند. اجرای PHP/SQLite و آزمون هم‌زمان واقعی هنوز انجام نشده است.

## ممیزی تراکنش پیش‌نویس CMS و بازیابی نشانگر مقاله — ۱۴۰۵/۱۰/۰۱

در `cms_content_repository_create()` ابتدا فایل منبع خصوصی ساخته و سپس رکورد SQL در تراکنش درج می‌شود. در شکست پیش از تلاش commit، تراکنش باز rollback و فایل منبع تازه‌ساخته‌شده جبران می‌شود. از لحظه‌ای که commit فراخوانی می‌شود، نتیجه شکست می‌تواند مبهم باشد؛ بنابراین فایل منبع عمداً حذف نمی‌شود تا اگر commit واقعاً انجام شده، رکورد SQL به فایل منبع یتیم تبدیل نشود. پس از بازگشت موفق repository، `content_studio_create_cms_draft_unlocked()` نشانگر `cms_draft` را در JSON مقاله می‌نویسد. اگر این ذخیره شکست بخورد، retry ابتدا بر اساس نوع و نامک مقاله رکورد موجود را پیدا می‌کند و فقط با تطابق نشانگر مبدأ شامل module/article_file/order_id و هش SHA-256 کامل مقاله آن را بازیابی می‌کند؛ برخورد با نامک متعلق به محتوای دیگر رد می‌شود. قفل مشترک صف که در مرحله قبل به wrapper ورود تحویل نیز افزوده شد، عملیات ایجاد/بازیابی پیش‌نویس را با تغییرات مقاله سریالی می‌کند. در این مرحله نقص قطعی runtime پیدا نشد؛ assertionهای استاتیک برای ترتیب commit/نشانگر، مسیر بازیابی دقیق و سیاست جبران فایل منبع افزوده شدند. تست واقعی PHP/PDO و تزریق خطا پس از commit هنوز اجرا نشده‌اند.


## ممیزی انتشار محتوا و خروجی چندزبانه — ۱۴۰۵/۱۰/۰۱

- نسخه فارسی محتوای CMS هنگام درخواست از رکورد منتشرشده و منبع JSON رندر می‌شود؛ برای آن فایل HTML ثابتِ مقاله/برگه ساخته نمی‌شود. خروجی HTML مستقل در مسیر زبان‌های ترجمه‌شده نگهداری می‌شود.
- انتشار زمان‌بندی‌شده Content Studio ابتدا وضعیت رکورد CMS را از draft به published تغییر می‌دهد؛ سپس وضعیت فایل مقاله و فایل صف ثبت می‌شود و در پایان shared indexes/registry به‌روزرسانی می‌شوند. شکست ثبت فایل مقاله به needs_review و شکست registry sync به needs_sync تبدیل می‌شود؛ این مراحل تراکنش واحد با SQL نیستند.
- تغییر منبع و صف بازسازی چندزبانه در تراکنش repository ثبت می‌شوند. صف بازسازی برای jobهای متوقف‌شده lease/retry محدود دارد و خروجی‌های ترجمه‌شده فقط برای منبع منتشرشده و hash جاری بازسازی می‌شوند.
- انتشار ترجمه بررسی‌شده از قفل سراسری و journal خصوصی استفاده می‌کند؛ فایل stage و backup قبل از تغییر مقصد آماده می‌شوند، metadata در تراکنش SQL بررسی/به‌روزرسانی می‌شود، فایل مقصد با rename اتمیک جایگزین می‌شود و در commit نامشخص journal برای بازیابی نگه داشته می‌شود. بازیابی بر اساس وضعیت DB و hash فایل تصمیم می‌گیرد.
- **ریسک قطعی برای پیگیری:** رویدادهای خودکار پس از commit محتوا در outbox فایل‌محور ثبت می‌شوند. اگر enqueue شکست بخورد، caller خطا را فقط log می‌کند؛ انتشار rollback نمی‌شود و تضمین durable retry برای رویداد از دست‌رفته در این مسیر مشاهده نشد. راه‌حل اصولی، outbox پایدار با ثبت اتمیک در همان تراکنش تغییر وضعیت محتوا و worker idempotent است؛ تا پیش از آن، سفارش SEO/رویداد انتشار را در محیط واقعی کامل و تضمین‌شده فرض نکنید.
- این مرحله ممیزی سورس است؛ PHP/XAMPP، تزریق خطای فایل/DB، اجرای workerها و آزمون واقعی چندزبانه انجام نشده‌اند.


## ممیزی بازیابی ترجمه، تحویل جزئی و وضعیت jobها — ۱۴۰۵/۱۰/۰۷

### اصلاحات قطعی روی main
- ورود bundle چندمحتوایی اکنون پس از commit مستقل shared، در صورت شکست staging محتوای بعدی، shared chrome را از داده commit‌شده می‌سازد و job مشترک را فقط در صورت موفقیت ساخت done می‌کند؛ در صورت needs_translation یا exception، job با failed و last_error باقی می‌ماند و خطای اصلی staging دوباره پرتاب می‌شود.
- مسیر انتشار canonical HTML تا آماده‌شدن header/footer زبان مقصد متوقف می‌شود؛ خروجی ناقص یا فارسی‌دار دیگر با وجود job ظاهراً موفق منتشر نمی‌شود.
- پس از دریافت موفق replacement، فقط سفارش‌های returned متصل به همان replacement دوباره ارزیابی می‌شوند. صفحات کاملِ قابل بازیابی از حافظه تا تکمیل shared delta معلق می‌مانند و پس از دریافت shared correction منتشر می‌شوند.
- در بازیابی صفحه از حافظه، job قبلاً پیش از انتشار done می‌شد. اکنون برای محتوایی که نیازمند بازسازی/انتشار است، done فقط پس از موفقیت انتشار ثبت می‌شود و خطای import/publish وضعیت failed و last_error می‌گیرد. محتوای منتشرشده و معتبر برای hash فعلی می‌تواند بدون انتشار مجدد done شود.
- در بازسازی سفارش اصلاحی، بستهٔ بدون delta که حافظهٔ تأییدشدهٔ کامل دارد دیگر سفارش چندمحتوایی را بی‌دلیل مسدود نمی‌کند؛ بسته از حافظه بازسازی می‌شود و فقط deltaهای باقی‌مانده وارد replacement می‌شوند.
- وضعیت انتشار جزئی حفظ می‌شود: job محتوای موفق بلافاصله done می‌شود و archive، sitemap و alternate-linkهای محتوای منتشرشده پیش از بازپرتاب خطای صفحهٔ بعد finalize می‌شوند.

### Fault-injection واقعی MariaDB
در Tools/akam/test_mariadb_migrations.php با trigger واقعی دیتابیس این موارد آزمایش شدند:
1. شکست staging بستهٔ دوم پس از staging بستهٔ اول؛ صفحهٔ اول زنده می‌ماند، candidate آن حفظ می‌شود و صفحهٔ دوم/خروجی عمومی آن ایجاد نمی‌شود.
2. retry همان delivery با شکست publish صفحهٔ دوم؛ صفحهٔ اول منتشر می‌ماند و صفحهٔ دوم در review با pending candidate حفظ می‌شود.
3. retry دوبارهٔ همان delivery؛ هر دو صفحه منتشر می‌شوند، تعداد entryها و segment-memoryها تکراری نمی‌شود.
4. commit مستقل shared و شکست staging صفحه؛ shared job و header/footer مستقل finalize می‌شوند.
5. shared package ناقص؛ job به failed می‌رود و header/footer معتبر قبلی دست‌نخورده می‌ماند؛ دریافت کامل بعدی همان job را به done بازمی‌گرداند.
6. fixture انتشار عربی نیز پیش از انتشار، shared chrome کامل همان زبان را می‌سازد.

### شواهد CI روی کد f97a0ebe3bdd0f07b616829c6262982d10053507
- PHP syntax and tests — run 52358907692: موفق؛ ۵۴ تست PHP، صفر شکست؛ Node syntax ۳۷/۳۷ و Node tests ۶/۶.
- PHP module checks — run 52358907822: موفق؛ multilingual schema contract ۴۶۸ assertion و translation contract ۳۴۹ assertion.
- MariaDB integration — run 52358907811: هر دو MariaDB 10.11 و 11.4 موفق؛ هرکدام ۲۰۱ assertion.
- Windows tests — run 52358907869: موفق.
- Expanded UI/SEO — run 52358907826: هر ۶ job موفق، شامل SEO/package، sitemap چندزبانه، public UI، JavaScript، Firefox و WebKit.
- SHA کد بررسی‌شده: f97a0ebe3bdd0f07b616829c6262982d10053507؛ commitهای بعدی فقط تاریخچهٔ تست، آرشیو و فهرست کارهای باقی‌مانده را به‌روزرسانی کرده‌اند.

این تست‌ها رفتار runtime را در پایگاه‌های CI اثبات می‌کنند؛ داده‌های خصوصی نصب XAMPP هنوز با اجرای محلی بررسی نشده‌اند.

## ممیزی منبع immutable سفارش‌های ترجمه و جداسازی مالکیت — ۱۴۰۵/۱۰/۰۷

### یافته‌ها و اصلاحات
- فایل محلی هر سفارش پس از ارسال، فقط داده‌های چرخهٔ عمر/مدیریتی را نگه می‌دارد؛ بستهٔ کامل ترجمه در فایل immutable سفارش GitHub باقی می‌ماند. دو مسیرِ بررسی پوشش سفارش‌های ارسال‌شده و بازسازی سفارش‌های returned/needs_revision قبلاً در بعضی شاخه‌ها به bundle محلی تکیه می‌کردند؛ در سفارش‌های جدید این فیلد وجود ندارد.
- تابع cms_multilingual_order_immutable_bundle() اضافه شد. این تابع بستهٔ مرجع را از مسیر دقیق سفارش GitHub می‌خواند و module، site ownership در صورت وجود شناسهٔ سایت، internal/order ID، request ID، filename، order path و bundle_sha256 را اعتبارسنجی می‌کند.
- بازسازی سفارش اصلاحی اکنون بستهٔ اصلی را از منبع immutable می‌گیرد؛ اگر قابل تأیید نباشد، خطای مشخص ثبت می‌شود و سفارش قدیمی بی‌دلیل مرجوع یا به replacement دیگری متصل نمی‌شود.
- بررسی پوشش locale joinهای ارسال‌شده و replacement موجود نیز از همان بستهٔ immutable استفاده می‌کند. اگر بستهٔ remote قابل تأیید نباشد، چرخه متوقف می‌شود تا به‌جای ساخت سفارش تکراری، وضعیت بررسی شود.
- locale joinها اکنون بر اساس actor_id محدود می‌شوند؛ سفارش یا تحویل مدیر دیگر نمی‌تواند پوشش ترجمهٔ مدیر فعلی محسوب شود یا به‌روزرسانی شود.
- exceptionهای غیرمنتظره در بازسازی فوری و post-delivery اکنون به failures نتیجهٔ refresh اضافه می‌شوند تا در رابط GitHub مدیریت دیده شوند؛ وضعیت تحویل completed حفظ می‌شود و فقط بازیابی بعدی معوق می‌ماند.

### آزمون اجرایی
- akampack/tests/order_chatgpt_lifecycle_test.php: ۱۳۹ assertion موفق. با fake GitHub transport دو locale join immutable برای دو مدیر متفاوت و بستهٔ یکسان ساخته و ارسال شدند؛ هر مدیر فقط سفارش خودش را به‌عنوان پوشش معتبر بازیابی کرد.
- آزمون چرخه همچنین ثابت می‌کند فایل محلی order فاقد bundle کامل می‌تواند برای بررسی پوشش به نسخهٔ remote معتبر متصل شود.
- PHP tests: ۵۴/۵۴؛ Node syntax: ۳۷/۳۷؛ Node tests: ۶/۶.
- Multilingual schema contract: ۴۷۰ assertion؛ translation contract: ۳۴۹ assertion.
- MariaDB 10.11 و 11.4: هرکدام ۲۰۱ assertion موفق.
- Windows tests موفق؛ هر ۶ job مجموعهٔ expanded UI/SEO موفق، شامل SEO/package، sitemap چندزبانه، public UI، JavaScript، Firefox و WebKit.
- SHA کد و آزمون‌های بررسی‌شده: f0bd5fc489e6a82273229942b16259d65556319d. commitهای بعدی فقط مستندات و فهرست کارهای باز را تغییر می‌دهند.


- تکمیل آزمون fail-closed: پس از تغییر مصنوعی bundle در GitHub بدون تغییر bundle_sha256، بررسی join باید order-state-unverified برگرداند و هیچ سفارش تکراری نسازد. helper نیز به‌صورت مستقیم ثابت می‌کند بستهٔ دقیق از GitHub بازیابی می‌شود، درحالی‌که فایل محلی فقط metadata دارد.
- اعتبارسنجی candidate replacement نیز اکنون actor_id را با actor سفارش مبدأ تطبیق می‌دهد؛ replacement متعلق به مدیر دیگر قابل reuse نیست.
- دو خطای exception در بازسازی فوری و post-delivery به failures نتیجهٔ refresh اضافه می‌شوند؛ قرارداد PHP این رفتار را کنترل می‌کند.
- CI نهایی روی SHA f0bd5fc4: PHP 54/54، Node syntax 37/37، Node tests 6/6، lifecycle 139 assertion، schema contract 470، translation contract 349، MariaDB 10.11/11.4 هرکدام 201 assertion، Windows موفق و هر 6 job expanded UI/SEO موفق.

توجه: چرخهٔ کامل needs_revision → replacement → returned → delivery → completed → post-delivery reconciliation هنوز به‌طور یکپارچه با DB و GitHub fixture واحد اجرا نشده است؛ این بخش همچنان در Remaining work.md باز است.
