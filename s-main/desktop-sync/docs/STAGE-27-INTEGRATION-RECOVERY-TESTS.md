# مرحله ۲۷ — تست یکپارچه، قطعی شبکه، conflict و بازیابی

## پوشش تست
فایل test/integration-recovery.test.js چند ماژول اصلی را با فایل‌سیستم موقت و داده ساختگی به‌صورت end-to-end ترکیب می‌کند:

1. **Inbox، restart و cursor**
   - دریافت صفحه و ذخیره رمزگذاری‌شده.
   - ساخت مجدد DataSyncStore و بازیابی همان صفحه pending.
   - تزریق شکست پیش از اعمال محلی؛ صفحه pending و cursor قبلی باید حفظ شوند.
   - پس از اعمال موفق شبیه‌سازی‌شده، baseline و tombstone در SQLite ثبت می‌شوند.
   - cursor فقط پس از acknowledge جلو می‌رود و acknowledge تکراری idempotent است.

2. **قطع شبکه و Outbox**
   - خطای اتصال پس از dispatch درخواست شبیه‌سازی می‌شود.
   - retry باید همان Idempotency-Key را حفظ کند.
   - دو worker هم‌زمان برای یک batch فقط یک claim موفق می‌گیرند.
   - پاسخ موفق باید atomic و دارای batchId منطبق باشد.

3. **Conflict**
   - ویرایش متفاوت هم‌زمان در local و remote به conflict تبدیل می‌شود.
   - local modify در برابر remote tombstone نیز conflict است.
   - revision سرور opaque است و برای تعیین ترتیب به‌صورت عددی یا لغوی مقایسه نمی‌شود.
   - physical delete در خروجی غیرفعال باقی می‌ماند.

4. **Backup و Rollback**
   - Backup فایل محلی از مقصد آزمایشی گرفته و hash آن verify می‌شود.
   - پس از شبیه‌سازی انتقال، rollback فایل قبلی را بازیابی می‌کند.
   - اگر کاربر پس از آن فایل مقصد را تغییر دهد، rollback مجدد باید متوقف شود و تغییر کاربر حفظ شود.

5. **جداسازی پروفایل**
   - baseline و Inbox دو پروفایل مستقل باقی می‌مانند و داده یک پروفایل در دیگری ظاهر نمی‌شود.

## فایل‌ها و اجرا
- test/integration-recovery.test.js
- src/data-sync-store.js
- src/data-database.js
- src/data-preview.js
- src/data-conflict.js
- src/backup-manager.js
- src/rollback-manager.js
- اجرای کامل با npm test از پوشه desktop-sync.

## نتیجه CI
- GitHub Actions Unit Tests: موفق؛ ۱۸۵ تست، ۱۸۵ pass، صفر fail.
- GitHub Actions PHP syntax check: موفق.
- هشدار experimental مربوط به node:sqlite در CI مشاهده شد؛ تست‌ها با موفقیت کامل شدند.
- تست GUI Electron و safeStorage واقعی Windows و API staging همچنان اجرا نشده‌اند.

## محدودیت‌های آزمون
- شبکه با mock server درون تست شبیه‌سازی می‌شود؛ سایت staging واقعی فراخوانی نشده است.
- SQLite واقعی Node در محیط CI استفاده می‌شود، اما دیتابیس production یا WordPress تغییر نمی‌کند.
- adapter رمزنگاری mock است؛ Electron safeStorage واقعی و GUI ویندوز در smoke test جداگانه بررسی می‌شوند.
- این مرحله API apply واقعی، physical delete یا اعمال خودکار داده در WordPress را فعال نمی‌کند.
- قطع شبکه پس از dispatch می‌تواند مبهم باشد؛ تضمین exactly-once تنها با idempotency سمت سرور قابل اتکا است، نه با retry کلاینت به‌تنهایی.

## مرحله بعد
مرحله ۲۸: سخت‌سازی امنیت، لاگ و حفاظت از داده حساس.
