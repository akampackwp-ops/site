# گزارش مراحل ۱۵۹۶ تا ۱۶۰۰ — ترکیب حالت‌های دسترس‌پذیری

## هدف
آزمودن پیوند پرش در شرایط هم‌زمان forced-colors، increased-contrast و reduced-motion؛ ترکیبی که می‌تواند تعارض بین قواعد رسانه‌ای و انتقال فوکوس را آشکار کند.

## تغییرات
- در `theme/tests/run_mother_playwright.py` یک تعامل واقعی Chromium اضافه شد که هر سه media preference را هم‌زمان فعال می‌کند.
- پس از Tab، آزمون پایان انتقال فوکوس را با انتظار مبتنی بر computed transform تأیید می‌کند؛ این کار از ثبت هندسهٔ میانی transition جلوگیری می‌کند.
- آزمون فوکوس واقعی، outline solid حداقل ۳px، نمایش پیوند، scroll-behavior:auto، حداقل بودن زمان transition/animation و نبود overflow افقی را می‌سنجد.
- در پایان، emulation هر سه preference به حالت پیش‌فرض برگردانده می‌شود.
- چک‌لیست واکنش‌گرایی و استاندارد عمومی توسعه وب به‌روزرسانی شدند.

## نتیجه
- GitHub Actions: https://github.com/akampackwp-ops/site/actions/runs/44897099444
- اجرای نهایی موفق شد. در حالت ترکیبی، فوکوس واقعی برقرار بود، outline برابر ۴px و solid بود، پیوند قابل مشاهده بود، scroll-behavior برابر auto و overflow افقی false بود.
- مدت transition و animation برابر 0.00001s گزارش شد.
- اجرای اولیه نشان داد که خواندن هندسه بلافاصله پس از Tab ممکن است پیش از پایان transition انجام شود؛ انتظار صریح پایان transform اضافه و اجرای مجدد موفق شد.
- هیچ درخواست خارجی، پاسخ ناموفق، خطای صفحه یا خطای console گزارش نشد.

## محدوده
این نتیجه مربوط به fixture مستقل و آزمون خودکار Chromium در CI است؛ ادعایی درباره Lighthouse، GTmetrix یا صفحات production نیست.
