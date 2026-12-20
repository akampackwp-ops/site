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
        if (files.reduce((total, file) => total + file.size, 0) > 524288000) return 'حجم مجموع فایل‌های هر نوبت نباید از ۵۰۰ مگابایت بیشتر باشد.';
        for (const file of files) {
            const extension = (file.name.split('.').pop() || '').toLowerCase();
            const extensionTypes = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', mp4: 'video/mp4', webm: 'video/webm' };
            const mime = allowed.includes(file.type) ? file.type : (extensionTypes[extension] || '');
            if (!allowed.includes(mime)) return 'فقط JPEG، PNG، WebP، MP4 و WebM پذیرفته می‌شوند.';
            if (file.size < 1 || file.size > (mime.startsWith('video/') ? 104857600 : 10485760)) return mime.startsWith('video/') ? 'حجم هر ویدئو باید حداکثر ۱۰۰ مگابایت باشد.' : 'حجم هر تصویر باید حداکثر ۱۰ مگابایت باشد.';
            if (mime.startsWith('video/')) {
                if (!['video/mp4', 'video/webm'].includes(mime)) return 'فقط ویدئوی MP4 یا WebM پذیرفته می‌شود.';
                continue;
            }
            // Image decoding is intentionally left to the server. Some browsers or
            // local security policies block decoding blob URLs, which rejected every
            // otherwise valid image before the upload request was sent.
            // The server verifies the real MIME type, dimensions and pixel count.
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

    document.querySelectorAll('.media-edit').forEach(editForm => {
        const field = editForm.querySelector('input[name="alt_text"]');
        const status = editForm.closest('.media-card')?.querySelector('[data-alt-status]');
        if (!field || !status) return;
        let timer = 0;
        let hideTimer = 0;
        const showStatus = (message, error = false, hideAfter = 0) => {
            window.clearTimeout(hideTimer);
            status.textContent = message;
            status.classList.toggle('is-error', error);
            status.classList.add('is-visible');
            if (hideAfter > 0) hideTimer = window.setTimeout(() => status.classList.remove('is-visible'), hideAfter);
        };
        const hideStatus = () => {
            window.clearTimeout(hideTimer);
            status.classList.remove('is-visible', 'is-error');
            status.textContent = '';
        };
        let lastSaved = field.value;
        let saving = false;
        let saveAgain = false;
        const save = async () => {
            if (field.value === lastSaved) { hideStatus(); return; }
            if (saving) { saveAgain = true; return; }
            saving = true;
            showStatus('در حال ذخیره…');
            const submittedValue = field.value;
            try {
                const response = await fetch(editForm.getAttribute('action') || window.location.pathname, {
                    method: 'POST',
                    body: new FormData(editForm),
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                });
                if (response.redirected) throw new Error('پاسخ سرور به صفحه دیگری منتقل شد؛ احتمالاً نشست مدیریت منقضی شده است.');
                const responseText = await response.text();
                if (!response.ok) throw new Error('HTTP ' + response.status + (responseText ? ': ' + responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180) : ''));
                let result;
                try { result = JSON.parse(responseText); } catch (_) { throw new Error('پاسخ سرور JSON معتبر نیست: ' + responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 140)); }
                if (!result || result.ok !== true) throw new Error('سرور ذخیره را تأیید نکرد.');
                lastSaved = submittedValue;
                showStatus('ذخیره شد', false, 1800);
            } catch (error) {
                showStatus('ذخیره نشد؛ ' + (error?.message || 'خطای نامشخص'), true);
            } finally {
                saving = false;
                // Retry only when the user changed the value while this request
                // was in flight. A failed request with unchanged input must not loop.
                if (saveAgain || field.value !== submittedValue) {
                    saveAgain = false;
                    window.clearTimeout(timer);
                    timer = window.setTimeout(save, 250);
                }
            }
        };
        field.addEventListener('input', () => {
            showStatus('ذخیره پس از تایپ…');
            window.clearTimeout(timer);
            timer = window.setTimeout(save, 650);
        });
        field.addEventListener('blur', () => {
            window.clearTimeout(timer);
            save();
        });
        editForm.addEventListener('submit', event => event.preventDefault());
    });

    document.querySelectorAll('[data-media-delete]').forEach(deleteForm => {
        deleteForm.addEventListener('submit', event => {
            if (!window.confirm('این فایل برای همیشه از کتابخانه رسانه حذف شود؟')) event.preventDefault();
        });
    });
})();
