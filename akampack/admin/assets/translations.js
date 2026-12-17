'use strict';

(() => {
    const forms = document.querySelectorAll('[data-translation-rebuild]');
    const status = document.querySelector('[data-translation-rebuild-status]');
    if (!forms.length || !status) return;

    const setStatus = (message) => {
        status.textContent = message;
    };

    forms.forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const buttons = form.querySelectorAll('button[type="submit"],button:not([type])');
            buttons.forEach((button) => { button.disabled = true; });
            forms.forEach((other) => {
                other.querySelectorAll('button').forEach((button) => { button.disabled = true; });
            });

            const payload = new FormData(form);
            payload.set('mode', 'queue');
            let first = true;
            let totalProcessed = 0;
            let totalFailed = 0;

            try {
                while (true) {
                    if (!first) {
                        payload.set('mode', 'process');
                        payload.delete('force');
                    }
                    const response = await fetch(form.action, {
                        method: 'POST',
                        body: payload,
                        credentials: 'same-origin',
                        headers: { 'Accept': 'application/json' }
                    });
                    const result = await response.json();
                    if (!response.ok || result.error) {
                        throw new Error(result.error || 'پاسخ سرور برای بازسازی معتبر نیست.');
                    }
                    totalProcessed += Number(result.processed || 0);
                    totalFailed += Number(result.failed || 0);
                    setStatus(
                        'پردازش شده: ' + totalProcessed +
                        ' | ناموفق: ' + totalFailed +
                        ' | باقی‌مانده: ' + Number(result.remaining || 0)
                    );
                    first = false;
                    if (Number(result.remaining || 0) < 1) break;
                }
                setStatus(
                    totalFailed > 0
                        ? 'بازسازی تمام شد؛ ' + totalProcessed + ' مورد پردازش و ' + totalFailed + ' مورد ناموفق بود. گزارش PHP را بررسی کن.'
                        : 'بازسازی کامل شد؛ ' + totalProcessed + ' مورد پردازش شد.'
                );
                window.location.reload();
            } catch (error) {
                setStatus(error instanceof Error ? error.message : 'بازسازی متوقف شد.');
            } finally {
                forms.forEach((other) => {
                    other.querySelectorAll('button').forEach((button) => { button.disabled = false; });
                });
            }
        });
    });
})();
