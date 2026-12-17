'use strict';

document.addEventListener('click', async (event) => {
    const button = event.target.closest('.media-copy');
    if (!button) return;
    const details = button.closest('.media-details');
    const field = details?.querySelector('.media-public-url');
    if (!(field instanceof HTMLInputElement)) return;

    const originalLabel = 'کپی نشانی تصویر';
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(field.value);
        } else {
            field.focus();
            field.select();
            if (!document.execCommand('copy')) throw new Error('copy unavailable');
        }
        button.textContent = 'نشانی کپی شد';
    } catch {
        field.focus();
        field.select();
        button.textContent = 'نشانی را انتخاب و کپی کنید';
    }
    window.setTimeout(() => {
        if (button.isConnected) button.textContent = originalLabel;
    }, 2200);
});

const mediaFileInput = document.querySelector('input[name="media_file"]');
if (mediaFileInput instanceof HTMLInputElement) {
    const status = document.createElement('p');
    status.className = 'media-upload-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    mediaFileInput.insertAdjacentElement('afterend', status);

    mediaFileInput.addEventListener('change', async () => {
        const file = mediaFileInput.files?.[0];
        status.textContent = '';
        if (!file) return;
        const allowed = ['image/jpeg', 'image/png', 'image/webp'];
        if (!allowed.includes(file.type)) {
            status.textContent = 'فقط تصویرهای JPEG، PNG و WebP پذیرفته می‌شوند.';
            mediaFileInput.value = '';
            return;
        }
        if (file.size < 1 || file.size > 10485760) {
            status.textContent = 'حجم تصویر باید حداکثر ۱۰ مگابایت باشد.';
            mediaFileInput.value = '';
            return;
        }

        const objectUrl = URL.createObjectURL(file);
        try {
            const dimensions = await new Promise((resolve, reject) => {
                const image = new Image();
                image.onload = () => resolve({ width: image.naturalWidth, height: image.naturalHeight });
                image.onerror = () => reject(new Error('invalid image'));
                image.src = objectUrl;
            });
            if (dimensions.width < 1 || dimensions.height < 1
                || dimensions.width > 10000 || dimensions.height > 10000
                || dimensions.width * dimensions.height > 40000000) {
                status.textContent = 'ابعاد تصویر از محدودیت مجاز بیشتر است.';
                mediaFileInput.value = '';
                return;
            }
            status.textContent = 'تصویر معتبر است: ' + dimensions.width + ' × ' + dimensions.height + ' پیکسل.';
        } catch {
            status.textContent = 'خواندن تصویر انتخاب‌شده ممکن نیست.';
            mediaFileInput.value = '';
        } finally {
            URL.revokeObjectURL(objectUrl);
        }
    });
}
