# معماری رابط کاربری، پوسته مشترک و تعاملات مرورگر

> این سند از بررسی ایستای شاخه `main` تهیه شده است. ظاهر واقعی در مرورگر، حالت‌های موبایل و دسترس‌پذیری با تست دستی تأیید نشده‌اند.

## 1) نقطه ورود و ساخت صفحه

`index.php` نقطه ورود پنل است:
1. `app/bootstrap.php`، helperها، امنیت و auth بارگذاری می‌شوند.
2. اتصال PDO و کاربر فعال بررسی می‌شود؛ در نبود اتصال/کاربر به login هدایت می‌شود.
3. `config/modules.php` به‌عنوان رجیستری moduleها خوانده می‌شود.
4. مقدار `?module=` تعیین می‌کند کدام فایل PHP اجرا شود.
5. `app/views/header.php` پوسته، منو و اسکریپت‌های مشترک را باز می‌کند.
6. entry همان ماژول با `require` اجرا می‌شود.
7. `app/views/footer.php` دیالوگ تأیید، toast و اسکریپت‌های پایانی را اضافه می‌کند.

ماژول‌ها در این ساختار صفحه کامل مستقل نیستند؛ معمولاً یک fragment PHP هستند که در layout مشترک render می‌شوند. اگر endpoint مستقل JSON یا فایل رسانه‌ای لازم است، باید مانند endpointهای جداگانه ساخته شود و bootstrap/auth/security را خودش به‌درستی بارگذاری کند.

## 2) رجیستری و دسترسی نقش‌ها

رجیستری فعلی در `config/modules.php` شامل dashboard، model-title-test، user-management، seo-analysis-history، content-operations، keyword-bank، image-style-library، prepared-messages، feedback-inbox، wordpress-publishing، instagram-connect، jobs و seo-check است.

نکات مهم از کنترل فعلی `index.php`:
- کاربر غیرمدیر فقط به فهرست ثابت `customerModules` شامل wordpress-publishing، instagram-connect، jobs، seo-check و seo-analysis-history می‌رسد.
- مدیر از بیشتر صفحات مشتری به dashboard redirect می‌شود؛ seo-check و seo-analysis-history استثنا هستند.
- بنابراین وجود یک کلید در رجیستری به‌تنهایی دسترسی آن را مجاز نمی‌کند.
- منو در header شرط‌های جداگانه دارد و `seo-analysis-history` از آرایه منو حذف می‌شود؛ این منطق نمایش را با مجوز endpoint یکی ندانید.
- هر صفحه حساس باید در خود module و endpoint مستقیم نیز role/ownership را کنترل کند؛ پنهان‌کردن لینک امنیت نیست.

هنگام افزودن module:
1. entry را در رجیستری ثبت کنید.
2. مجوز role را در router و خود صفحه مشخص کنید.
3. endpointها و فایل‌های رسانه‌ای مستقیم را جداگانه محافظت کنید.
4. منوی admin/customer و active state را با رفتار واقعی همگام کنید.
5. fallback برای module ناموجود و دسترسی غیرمجاز را تست کنید.

## 3) پوسته و دارایی‌های مشترک

| مسیر | مسئولیت |
|---|---|
| `app/views/header.php` | HTML head، Vazirmatn، CSS اصلی، topbar، منو، منطق سطح کاربر و برخی تعاملات مشترک |
| `app/views/footer.php` | اسکریپت‌های عمومی، افزودن آیکون به عنوان صفحه، دیالوگ تأیید و toast |
| `assets/css/app.css` | پوسته اصلی، layout، فرم‌ها، جدول‌ها، اجزای مشترک و CSS تجمیع‌شده برخی ماژول‌ها |
| `assets/css/app-dark.css` | فایل CSS موازی؛ وجود آن به معنی فعال بودن خودکار حالت تاریک نیست |
| `assets/js/app.js` | در حال حاضر placeholder مشترک؛ منطق اختصاصی باید در فایل همان ماژول باشد |
| `assets/js/fa-localize.js` | بارگذاری محلی‌سازی تاریخ/اعداد فارسی |
| `modules/*/assets/...` | دارایی‌های مختص ماژول، مانند jobs و WordPress publishing |

فونت Vazirmatn از فایل محلی `assets/fonts/webfonts/Vazirmatn[wght].woff2` بارگذاری می‌شود؛ وابستگی به فونت CDN لازم نیست. CSS اصلی بسیار بزرگ است و بخش‌هایی از CSS ماژول‌ها در آن تجمیع شده‌اند. قبل از افزودن rule جدید، selectorهای موجود و overrideهای انتهای فایل را جست‌وجو کنید؛ rule تکراری ممکن است فقط به‌دلیل ترتیب فایل اثر متفاوتی بگذارد.

در header نسخه query برای `app.css?v=32` وجود دارد؛ بعد از تغییر CSS اگر cache مرورگر نسخه قدیمی را نشان داد، نسخه asset را آگاهانه به‌روزرسانی کنید. این کار را بدون تغییر واقعی فایل انجام ندهید.

## 4) قراردادهای تعامل JavaScript

- برای رویدادهای DOM از `DOMContentLoaded` استفاده شده است.
- درخواست‌های هم‌مبدأ معمولاً با `fetch`، `credentials: 'same-origin'` و `FormData` ارسال می‌شوند.
- پاسخ JSON باید هم HTTP status و هم فیلد موفقیت را بررسی کند؛ پاسخ HTML ناشی از خطای PHP ممکن است خطای parse JSON بدهد.
- فرم‌های POST باید CSRF token را همراه داشته باشند و سمت سرور نیز متد/توکن را بررسی کند.
- کنترل‌های در حال ارسال باید موقتاً disabled شوند و در `finally` به حالت مناسب برگردند.
- پیام وضعیت را داخل UI نمایش دهید؛ از اتکا به alert بومی مرورگر خودداری کنید، چون footer آن را override می‌کند.

### APIهای عمومی UI

در `app/views/footer.php`:
- `window.appConfirm(message, options)` یک Promise با نتیجه true/false برمی‌گرداند و dialog مشترک را باز می‌کند.
- فرم دارای `data-app-confirm` در capture phase متوقف می‌شود؛ پس از تأیید با `requestSubmit` دوباره ارسال می‌شود.
- `window.appAlert(message)` یک toast با زمان نمایش محدود می‌سازد.
- `window.alert` به `appAlert` متصل می‌شود.

در header، پیام خطای مشترک نیز به رابط وضعیت/toast متصل شده است. هنگام توسعه از نام APIهای موجود استفاده کنید و helper موازی با رفتار متفاوت نسازید.

## 5) الگوهای واقعی در ماژول‌ها

### فعال‌سازی عملیات محتوا

header فقط در صفحات wordpress-publishing، instagram-connect و jobs برای کاربر غیرمدیر script فعال‌سازی را inject می‌کند:
- ابتدا action=status به `operations_api.php` می‌فرستد.
- سپس activate/deactivate انجام می‌شود.
- بعد از فعال‌سازی، درخواست جداگانه برای ساخت keyword bank ارسال می‌شود.
- موفقیت فعال‌سازی و شکست ساخت keyword bank دو نتیجه مستقل‌اند؛ UI باید همین تفاوت را حفظ کند.

این کد در header است، نه در `assets/js/app.js`. هنگام تغییر متن/وضعیت دکمه، هر سه صفحه و حالت بارگذاری/خطا را بررسی کنید.

### پیام‌های آماده

`modules/prepared-messages/index.php` صفحه مدیرمحور برای ایجاد/ویرایش/حذف/فعال‌سازی پیام‌هاست:
- جدول `prepared_messages` در زمان اجرا ساخته/تکمیل می‌شود.
- تصویر در `storage/private/prepared-messages` نگهداری می‌شود.
- آپلود با سقف ۱۰ MiB، `is_uploaded_file`، تشخیص MIME با finfo و `getimagesize` و allowlist JPEG/PNG/WebP بررسی می‌شود.
- نام فایل تصادفی ساخته می‌شود و نام اصلی کاربر به‌عنوان مسیر ذخیره نمی‌شود.
- تصویر از endpoint محافظت‌شده `modules/prepared-messages/image.php?id=...` سرو می‌شود؛ endpoint مدیر و فایل را با realpath زیر پوشه مجاز محدود می‌کند.
- زمان‌های انتخابی در `time_slots` JSON ذخیره می‌شوند.

وجود time slots در UI به‌تنهایی اثبات نمی‌کند scheduler یا ارسال خودکار فعال است. این صفحه را فقط مدیریت محتوای آماده توصیف کنید مگر اینکه worker/scheduler واقعی جداگانه بررسی و تأیید شده باشد.

### صندوق بازخورد مدیر

`modules/feedback/index.php` اعلان‌ها و feedback را نشان می‌دهد. mark-read و delete با fetch به endpointهای مستقل می‌روند و در صورت شکست برخی مسیرها fallback دارند. endpointهای مستقیم باید همان کنترل admin/POST/CSRF را داشته باشند؛ کد مرورگر جایگزین کنترل سرور نیست.

## 6) قواعد طراحی و نگهداری UI

- جهت صفحه و متن فارسی را در نظر بگیرید؛ متن‌های کاربر و داده‌های دیتابیس را با helper escape مانند `e()` چاپ کنید.
- label باید به input متناظر وصل باشد؛ برای modal از `role="dialog"`، `aria-modal` و عنوان قابل ارجاع استفاده کنید.
- دکمه عملیاتی باید `type="button"` یا `type="submit"` درست داشته باشد تا ارسال ناخواسته فرم رخ ندهد.
- حالت loading، disabled، موفقیت، خطا و empty state برای هر تعامل تعریف شود.
- روی موبایل عرض ثابت برای content/table/card نگذارید؛ CSS اصلی breakpointهای 900 و 480 پیکسل دارد، اما هر ماژول باید جداگانه بررسی شود.
- برای انیمیشن، `prefers-reduced-motion` را حفظ کنید.
- از افزودن کتابخانه/CDN یا فونت خارجی بدون نیاز و تأیید خودداری کنید.
- CSS/JS یک ماژول را در فایل همان ماژول نگه دارید، مگر اینکه واقعاً رفتار مشترک باشد.
- از تغییر سراسری selectorهای عمومی مثل `button`، `input` و `.panel` برای رفع مشکل یک صفحه پرهیز کنید؛ selector را scope کنید.

## 7) ریسک‌ها و مواردی که نیازمند بررسی بیشترند

- `assets/js/app.js` در حال حاضر placeholder است؛ نباید فرض شود منطق مشترک در آن پیاده‌سازی شده.
- `app.css` و `app-dark.css` فایل‌های بزرگ و موازی‌اند؛ یکسان‌بودن کامل یا فعال‌بودن theme تاریک از روی نام فایل قابل نتیجه‌گیری نیست.
- header منطق سطح‌بندی کاربر و درخواست‌های شبکه‌ای دارد؛ تغییر layout ممکن است منطق business را ناخواسته تحت تأثیر قرار دهد.
- CSS تجمیع‌شده و inline scriptهای header/footer coupling ایجاد می‌کنند؛ انتقال آن‌ها به فایل جدا باید با حفظ ترتیب بارگذاری، escaping و دسترسی CSRF انجام شود.
- صفحه prepared messages برای تغییر schema، DDL زمان اجرا اجرا می‌کند؛ با migration رسمی دیتابیس هماهنگ شود.
- رفتار واقعی keyboard focus، focus trap، screen reader، contrast، RTL در مرورگرهای مختلف و موبایل تست نشده است.

## 8) چک‌لیست تست رابط

- [ ] ورود با نقش admin و user و بررسی redirect و فهرست مجاز moduleها.
- [ ] درخواست مستقیم URL ماژول غیرمجاز و endpoint مستقل با نقش نامعتبر.
- [ ] بررسی تمام لینک‌های منو، active state و عنوان صفحه برای هر role.
- [ ] تست breakpointهای desktop/tablet/mobile و RTL.
- [ ] تست dialog تأیید با Enter، Escape، لغو و submitterهای متفاوت.
- [ ] تست toast و پیام خطا در پاسخ JSON نامعتبر یا خطای شبکه.
- [ ] تست فرم‌های fetch با CSRF معتبر/نامعتبر و session منقضی.
- [ ] تست آپلود و نمایش تصویر پیام آماده با MIME جعلی، فایل خراب و نام مسیر مخرب.
- [ ] بررسی focus، keyboard navigation، screen reader و prefers-reduced-motion.
- [ ] بررسی cache busting پس از تغییر CSS/JS.
- [ ] هیچ تست مرورگر یا runtime در این مرحله اجرا نشده است.


## ممیزی تکمیلی هدر مدیریتی و ساخت جدول اعلان‌ها

- در `app/views/header.php` هر درخواست صفحه با نقش admin، پیش از رندر، `CREATE TABLE IF NOT EXISTS admin_notifications` را اجرا می‌کند و سپس شمارنده اعلان‌های خوانده‌نشده را query می‌کند.
- این DDL به مسیر مشترک header متصل است؛ بنابراین صرف بازکردن هر صفحه مدیریتی می‌تواند وارد مسیر بررسی/قفل metadata دیتابیس شود، نه فقط صفحه صندوق پیام یا endpoint اعلان. اگر جدول وجود نداشته باشد، اولین درخواست مدیریتی آن را ایجاد می‌کند.
- کل عملیات در `try/catch` قرار دارد و خطا فقط در error log ثبت می‌شود؛ UI در همان پاسخ با شمارنده صفر ادامه می‌دهد. بنابراین نبود مجوز CREATE، خطای schema یا اختلال DB می‌تواند به‌جای پیام واضح، به شکل نبود اعلان نمایش داده شود. polling دوره‌ای footer ممکن است بعداً وضعیت را به‌روزرسانی کند، اما خطای اولیه را برای کاربر توضیح نمی‌دهد.
- پیشنهاد: DDL به migration/deployment منتقل شود و header فقط SELECT انجام دهد؛ در صورت شکست query، وضعیت شمارنده نامشخص/خطادار از صفر واقعی تفکیک شود. این مرحله فقط ممیزی ایستا است؛ هیچ schema یا endpointی تغییر نکرده و آزمون DB/runtime انجام نشده است.
