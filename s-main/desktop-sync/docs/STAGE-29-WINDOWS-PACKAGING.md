# بسته‌بندی ویندوز و انتشار آزمایشی — مرحله ۲۹

## خروجی‌های بسته‌بندی
- Electron Builder با خروجی x64 ویندوز اضافه شد.
- دو artifact تولید می‌شود: نصب‌کننده NSIS قابل انتخاب مسیر نصب و نسخه portable.
- نصب per-user است؛ elevation و نصب per-machine پیش‌فرض نیست.
- حذف برنامه، داده‌های کاربر در AppData را پاک نمی‌کند.
- ASAR فعال است و پوشه‌های تست/مستندات از بسته نهایی کنار گذاشته می‌شوند.
- خروجی‌ها در `desktop-sync/release/` ساخته می‌شوند و نباید commit شوند.

## CI و انتشار
- workflow ویندوز در `.github/workflows/desktop-sync-windows.yml` با اجرای دستی، تست‌ها را اجرا و سپس installer/portable را می‌سازد.
- اجرای دستی artifactهای unsigned را برای ۱۴ روز نگه می‌دارد.
- tag با قالب `desktop-sync-v*` باعث ایجاد GitHub Draft Release می‌شود؛ انتشار عمومی release نیازمند بازبینی و تأیید مالک است.
- امضای کد و timestamping هنوز پیکربندی نشده‌اند؛ SmartScreen ممکن است هشدار دهد. کلید امضا نباید در Repository قرار گیرد.

## به‌روزرسانی
- GitHub Releases به‌عنوان کانال انتشار و metadata استاندارد electron-builder تعریف شده است.
- بررسی/دانلود/نصب خودکار به‌روزرسانی در UI فعال نشده؛ تا زمان تکمیل امضای کد، سیاست انتشار و آزمون rollback، updater نباید خودکار اجرا شود.
- نسخه برنامه از `package.json` می‌آید؛ برای انتشار بعدی version را افزایش و tag متناظر ایجاد کنید.

## موارد تأییدنشده
- build واقعی Windows، نصب/حذف، portable، ارتقا از نسخه قبلی، safeStorage، native module compatibility و auto-update روی دستگاه واقعی باید در انتشار آزمایشی بررسی شوند.
- این commit فقط workflow و پیکربندی را ثبت می‌کند؛ artifact ویندوز در این محیط ساخته نشده است.
