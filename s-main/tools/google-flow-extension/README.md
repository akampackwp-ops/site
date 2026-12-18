# افزونه Ali Kave – Google Flow One Click

این افزونه برای انتقال تصویر مرجع و متن پرامپت از پنل alikave.ir به Google Flow ساخته شده است.

## نصب افزونه در Chrome

1. این پوشه را از مخزن دانلود کنید یا مخزن را Clone کنید.
2. در Chrome آدرس `chrome://extensions` را باز کنید.
3. گزینه **Developer mode** را روشن کنید.
4. روی **Load unpacked** کلیک کنید.
5. پوشه `tools/google-flow-extension` را انتخاب کنید.
6. تب پنل و تب Google Flow را Refresh کنید.
7. در Google Flow وارد یک پروژه شوید.

## اتصال دکمه پنل

در HTML پنل، دکمه ارسال را به این تابع وصل کنید:

```html
<button type="button" onclick="sendToFlow()">
  ارسال تصویر و پرامپت به Google Flow
</button>
```

تابع زیر را در اسکریپت همان صفحه قرار دهید:

```javascript
function sendToFlow() {
  const prompt = document.getElementById('promptText')?.value || '';
  const imageUrl = document.getElementById('myImage')?.src || '';

  if (!imageUrl) {
    showStatus('تصویری برای ارسال انتخاب نشده است.', 'error');
    return;
  }

  showStatus('در حال ارسال تصویر و پرامپت به Google Flow...', 'success');

  window.postMessage({
    type: 'ALI_FLOW_SEND',
    prompt,
    imageUrl
  }, location.origin);
}

window.addEventListener('message', (event) => {
  if (event.source !== window || event.origin !== location.origin) return;
  if (event.data?.type !== 'ALI_FLOW_RESULT') return;

  if (event.data.ok) {
    showStatus('تصویر و پرامپت به Google Flow ارسال شدند.', 'success');
  } else {
    showStatus('خطا در ارسال به Flow: ' + (event.data.error || 'خطای نامشخص'), 'error');
  }
});
```

## نکات مهم

- افزونه تب باز Google Flow را پیدا می‌کند؛ لازم نیست Flow را از داخل پنل باز کنید.
- تصویر در Service Worker افزونه دریافت می‌شود تا محدودیت CORS صفحه پنل مانع دریافت فایل نشود.
- افزونه تصویر و متن را وارد می‌کند و دکمه Generate را خودکار نمی‌زند.
- رابط Google Flow ممکن است تغییر کند. انتخاب‌گرهای کادر پرامپت و ورودی آپلود در `flow-content.js` نسخه اولیه هستند و باید در مرورگر واقعی آزمایش شوند.
- این افزونه فقط برای دامنه‌های تعریف‌شده در `manifest.json` فعال است.
