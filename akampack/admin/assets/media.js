'use strict';

(() => {
    const form = document.querySelector('[data-media-upload]');
    const input = form?.querySelector('input[type="file"][name="media_files[]"]');
    const dropzone = form?.querySelector('.media-dropzone');
    const status = form?.querySelector('[data-upload-status]');

    const validateFiles = async files => {
        const allowed = ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'];
        if (!files.length) return 'هنوز فایلی انتخاب نشده است.';
        if (files.length > 20) return 'در هر بار حداکثر ۲۰ فایل انتخاب کن.';
        if (files.reduce((total, file) => total + file.size, 0) > 125829120) return 'حجم مجموع فایل‌های هر نوبت نباید از ۱۲۰ مگابایت بیشتر باشد.';
        for (const file of files) {
            const extension = (file.name.split('.').pop() || '').toLowerCase();
            const extensionTypes = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', mp4: 'video/mp4', webm: 'video/webm' };
            const mime = allowed.includes(file.type) ? file.type : (file.type === '' ? (extensionTypes[extension] || '') : file.type);
            if (!allowed.includes(mime)) return 'فقط JPEG، PNG، WebP، MP4 و WebM پذیرفته می‌شوند.';
            if (file.size < 1 || file.size > (mime.startsWith('video/') ? 104857600 : 10485760)) return mime.startsWith('video/') ? 'حجم هر ویدئو باید حداکثر ۱۰۰ مگابایت باشد.' : 'حجم هر تصویر باید حداکثر ۱۰ مگابایت باشد.';
            if (mime.startsWith('video/')) {
                if (!['video/mp4', 'video/webm'].includes(mime)) return 'فقط ویدئوی MP4 یا WebM پذیرفته می‌شود.';
                continue;
            }
            const url = URL.createObjectURL(file);
            try {
                const dimensions = await new Promise((resolve, reject) => {
                    const image = new Image();
                    image.onload = () => resolve({ width: image.naturalWidth, height: image.naturalHeight });
                    image.onerror = () => reject(new Error('invalid image'));
                    image.src = url;
                });
                if (dimensions.width < 1 || dimensions.height < 1
                    || dimensions.width > 10000 || dimensions.height > 10000
                    || dimensions.width * dimensions.height > 40000000) {
                    return 'ابعاد یکی از تصویرها از محدودیت مجاز بیشتر است.';
                }
            } catch {
                return 'خواندن یکی از تصویرهای انتخاب‌شده ممکن نیست.';
            } finally {
                URL.revokeObjectURL(url);
            }
        }
        return '';
    };

    const showSelection = async () => {
        if (!input || !status) return;
        const files = Array.from(input.files || []);
        if (!files.length) {
            status.textContent = 'تصویر یا ویدئو را اینجا رها کن یا روی + بزن؛ حداکثر ۲۰ فایل در هر نوبت.';
            return;
        }
        status.textContent = 'در حال بررسی ' + files.length + ' فایل…';
        const error = await validateFiles(files);
        if (error) {
            status.textContent = error;
            input.value = '';
            return;
        }
        status.textContent = files.length + ' فایل آماده بارگذاری است.';
    };

    if (form && input && dropzone && status) {
        input.addEventListener('change', showSelection);
        dropzone.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                input.click();
            }
        });
        ['dragenter', 'dragover'].forEach(type => dropzone.addEventListener(type, event => {
            event.preventDefault();
            dropzone.classList.add('is-dragging');
        }));
        ['dragleave', 'drop'].forEach(type => dropzone.addEventListener(type, event => {
            event.preventDefault();
            dropzone.classList.remove('is-dragging');
        }));
        dropzone.addEventListener('drop', event => {
            const files = Array.from(event.dataTransfer?.files || []);
            if (!files.length) return;
            if (files.length > 20) {
                status.textContent = 'در هر بار حداکثر ۲۰ فایل انتخاب کن.';
                return;
            }
            const transfer = new DataTransfer();
            files.forEach(file => transfer.items.add(file));
            input.files = transfer.files;
            showSelection();
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (form.dataset.submitting === '1') return;
            const files = Array.from(input.files || []);
            const error = await validateFiles(files);
            if (error) {
                status.textContent = error;
                return;
            }
            form.dataset.submitting = '1';
            status.textContent = 'در حال بارگذاری فایل‌ها…';
            const submit = form.querySelector('button[type="submit"]');
            if (submit) submit.disabled = true;
            HTMLFormElement.prototype.submit.call(form);
        });
    }

    document.querySelectorAll('[data-media-delete]').forEach(deleteForm => {
        deleteForm.addEventListener('submit', event => {
            if (!window.confirm('این تصویر برای همیشه از کتابخانه حذف شود؟')) event.preventDefault();
        });
    });
})();
