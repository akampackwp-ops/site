# مرحله ۲۴ — تشخیص conflict داده و tombstone حذف

## هدف
موتور مقایسه سه‌طرفه رکوردها را قبل از migration و اعمال دیتابیس پیاده می‌کند. در این مرحله هیچ تغییر دیتابیس یا API write انجام نمی‌شود.

## موتور تعارض
- فایل `src/data-conflict.js` تابع pure `compareDataSnapshots({base,local,remote})` را ارائه می‌دهد.
- هر snapshot آرایه‌ای از رکوردهای دارای شناسه opaque، state و data است؛ revision در صورت وجود فقط metadata است.
- fingerprint با SHA-256 روی JSON canonical با کلیدهای مرتب و state ساخته می‌شود.
- revisionهای server-owned opaque هستند؛ هیچ مقایسه عددی/لغوی revision برای تشخیص جدیدتر بودن انجام نمی‌شود.
- وضعیت‌های خروجی:
  - `unchanged`: هر دو سمت با baseline یکسان‌اند.
  - `local-only-change` / `remote-only-change`: فقط یک سمت تغییر کرده است.
  - `same-change` / `same-create`: دو سمت به محتوای یکسان رسیده‌اند.
  - `conflict`: ویرایش همزمان متفاوت، create همزمان متفاوت، delete-vs-modify یا tombstone بدون baseline.
  - `incomplete`: رکورد در یک یا هر دو سمت غایب است اما tombstone صریحی وجود ندارد.
- خروجی فقط گزارش است و `physicalDeleteEnabled=false` دارد.
- هیچ انتخاب خودکار برنده، merge خودکار یا overwrite انجام نمی‌شود.

## Tombstone / حذف منطقی
- tombstone باید `state=deleted`، `data={}`، revision غیرخالی و `deletedAt` معتبر ISO-8601 داشته باشد.
- رکورد فعال نمی‌تواند deletedAt غیر null داشته باشد.
- API فقط زمانی tombstone را می‌پذیرد که capabilities قابلیت `tombstones` را اعلام کند و collection دارای `supportsDelete=true` باشد.
- OpenAPI schema شرط deletedAt برای state=deleted را مستند می‌کند.
- Inbox رمزگذاری‌شده مرحله ۲۲، صفحه دارای tombstone را تا اعمال محلی و acknowledge حفظ می‌کند.
- UI تعداد tombstoneها، شناسه و زمان حذف را نشان می‌دهد و صریحاً اعلام می‌کند که حذف فیزیکی انجام نمی‌شود.
- نبود رکورد در یک صفحه یا snapshot به‌تنهایی به معنای حذف نیست و وضعیت incomplete می‌گیرد.

## محدودیت اتصال
- هنوز local database schema/migration وجود ندارد؛ بنابراین موتور به‌صورت pure/tested تحویل شده و داده local واقعی را نمی‌خواند.
- مرحله ۲۵ ساختار نسخه‌بندی‌شده baseline و tombstone را ایجاد می‌کند؛ مرحله ۲۶ موتور را به UI و local DB وصل می‌کند.
- endpointهای واقعی سمت سایت و staging همچنان باید نصب و آزمایش شوند.

## تست‌ها
- تغییر یک‌طرفه، تغییر همزمان یکسان/متفاوت، create conflict، delete-vs-modify، حذف بدون tombstone، tombstone بدون baseline، tombstone نامعتبر و شناسه تکراری.
- تست‌های HTTP برای رد tombstone بدون قابلیت server/collection و تست Inbox برای حفظ tombstone رمزگذاری‌شده.
- تست Electron GUI ویندوز و دیتابیس staging واقعی باقی است.
