'use strict';

(() => {
    const form = document.querySelector('[data-media-upload]');
    const input = form?.querySelector('input[type="file"][name="media_files[]"]');
    const dropzone = form?.querySelector('.media-dropzone');
    const status = form?.querySelector('[data-upload-status]');
    const readLimit = (key, fallback) => {
        const value = Number(form?.dataset[key]);
        return Number.isFinite(value) && value >= 0 ? Math.min(value, Number.MAX_SAFE_INTEGER) : fallback;
    };
    const maxImageBytes = readLimit('maxImageBytes', 10485760);
    const maxVideoBytes = readLimit('maxVideoBytes', 104857600);
    const maxBatchBytes = readLimit('maxBatchBytes', 524288000);
    const maxFiles = readLimit('maxFiles', 20);
    const sendAjax = async (targetForm, button) => {
        const response = await fetch(targetForm.getAttribute('action') || window.location.pathname, {
            method: 'POST', body: new FormData(targetForm), credentials: 'same-origin', cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        });
        if (response.redirected) throw new Error('نشست مدیریت منقضی شده است؛ دوباره وارد مدیریت شوید.');
        const responseText = await response.text();
        let result;
        try {
            result = JSON.parse(responseText);
        } catch (_) {
            const excerpt = responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160);
            const status = response.status ? ' (HTTP ' + response.status + ')' : '';
            throw new Error('پاسخ سرور JSON معتبر نیست' + status + (excerpt ? ': ' + excerpt : '.'));
        }
        if (!response.ok || !result || result.ok !== true) throw new Error(result?.message || 'عملیات رسانه انجام نشد.');
        return result;
    };

    const navigateAfterUpload = result => {
        const url = new URL(window.location.href);
        url.search = '';
        url.searchParams.set('uploaded', String(result.uploaded || 0));
        url.searchParams.set('failed', String(result.failed || 0));
        window.location.assign(url.toString());
    };

    const validateFiles = async files => {
        const allowed = ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'];
        if (!files.length) return 'هنوز فایلی انتخاب نشده است.';
        if (files.length > maxFiles) return 'در هر بار حداکثر ' + maxFiles + ' فایل با توجه به محدودیت هاست انتخاب کن.';
        if (files.reduce((total, file) => total + file.size, 0) > maxBatchBytes) return 'حجم مجموع فایل‌ها از محدودیت واقعی درخواست PHP این هاست بیشتر است.';
        for (const file of files) {
            const extension = (file.name.split('.').pop() || '').toLowerCase();
            const extensionTypes = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', mp4: 'video/mp4', webm: 'video/webm' };
            const mime = allowed.includes(file.type) ? file.type : (extensionTypes[extension] || '');
            if (!allowed.includes(mime)) return 'فقط JPEG، PNG، WebP، MP4 و WebM پذیرفته می‌شوند.';
            if (file.size < 1 || file.size > (mime.startsWith('video/') ? maxVideoBytes : maxImageBytes)) return mime.startsWith('video/') ? 'حجم هر ویدئو از محدودیت واقعی upload_max_filesize هاست بیشتر است.' : 'حجم هر تصویر از محدودیت واقعی upload_max_filesize هاست بیشتر است.';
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
            if (files.length > maxFiles) {
                status.textContent = 'در هر بار حداکثر ' + maxFiles + ' فایل با توجه به محدودیت هاست انتخاب کن.';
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
            const submit = form.querySelector('button[type="submit"]');
            if (submit) { submit.disabled = true; window.cmsAdminSaveState?.(submit, 'saving'); }
            status.textContent = 'در حال بارگذاری فایل‌ها…';
            try {
                const result = await sendAjax(form, submit);
                status.textContent = result.message || 'بارگذاری انجام شد.';
                window.cmsAdminSaveState?.(submit, 'success');
                const total = document.querySelector('.media-total-count');
                if (total && Number.isInteger(result.uploaded)) {
                    const current = Number((total.textContent.match(/[0-9,]+/) || ['0'])[0].replace(/,/g, '')) || 0;
                    total.textContent = new Intl.NumberFormat('fa-IR').format(current + result.uploaded) + ' فایل مطابق فیلتر';
                }
                input.value = '';
                navigateAfterUpload(result);
            } catch (uploadError) {
                status.textContent = uploadError instanceof Error ? uploadError.message : 'بارگذاری انجام نشد.';
                window.cmsAdminSaveState?.(submit, 'error', status.textContent);
            } finally {
                if (submit) submit.disabled = false;
                form.dataset.submitting = '0';
            }
        });
    }

    document.querySelectorAll('.media-scan-form').forEach(scanForm => {
        scanForm.addEventListener('submit', async event => {
            event.preventDefault();
            const button = scanForm.querySelector('button[type="submit"]');
            const status = document.querySelector('[data-media-scan-status]');
            if (!button || scanForm.dataset.submitting === '1') return;
            scanForm.dataset.submitting = '1';
            button.disabled = true;
            const originalLabel = button.textContent;
            button.textContent = 'در حال اسکن…';
            if (status) { status.hidden = false; status.textContent = 'در حال بررسی پوشه رسانه…'; status.classList.remove('is-error'); }
            window.cmsAdminSaveState?.(button, 'saving');
            let imported = 0;
            let duplicates = 0;
            let failed = 0;
            let batches = 0;
            let hasMore = false;
            let nextCursor = '';
            try {
                let cursorField = scanForm.querySelector('input[name="cursor"]');
                let previousCursor = cursorField?.value || '';
                do {
                    const result = await sendAjax(scanForm, button);
                    imported += Number.isInteger(result.imported) ? result.imported : 0;
                    duplicates += Number.isInteger(result.duplicates) ? result.duplicates : 0;
                    failed += Number.isInteger(result.failed) ? result.failed : 0;
                    batches++;
                    if (status) status.textContent = 'بررسی دسته ' + batches + '؛ ' + imported + ' فایل جدید، ' + duplicates + ' تکراری، ' + failed + ' ناموفق.';
                    hasMore = result.has_more === true && typeof result.next_cursor === 'string' && result.next_cursor !== '';
                    nextCursor = hasMore ? result.next_cursor : '';
                    if (hasMore) {
                        if (nextCursor === previousCursor) {
                            throw new Error('نشانگر اسکن تغییر نکرد؛ برای جلوگیری از تکرار بی‌پایان، اسکن متوقف شد.');
                        }
                        if (cursorField) cursorField.value = nextCursor;
                        else {
                            cursorField = document.createElement('input');
                            cursorField.type = 'hidden';
                            cursorField.name = 'cursor';
                            cursorField.value = nextCursor;
                            scanForm.append(cursorField);
                        }
                        previousCursor = nextCursor;
                        button.textContent = 'اسکن ' + batches + '…';
                    }
                } while (hasMore && batches < 50);

                const url = new URL(window.location.href);
                url.search = '';
                url.searchParams.set('imported', String(imported));
                url.searchParams.set('duplicates', String(duplicates));
                url.searchParams.set('import_failed', String(failed));
                url.searchParams.set('more', hasMore ? '1' : '0');
                if (hasMore && nextCursor) url.searchParams.set('cursor', nextCursor);
                if (status) status.textContent = 'اسکن تمام شد؛ در حال به‌روزرسانی کتابخانه…';
                window.location.assign(url.toString());
            } catch (scanError) {
                const message = scanError instanceof Error ? scanError.message : 'اسکن انجام نشد.';
                if (status) { status.hidden = false; status.textContent = message; status.classList.add('is-error'); }
                window.cmsAdminSaveState?.(button, 'error', message);
                button.textContent = originalLabel;
            } finally {
                button.disabled = false;
                scanForm.dataset.submitting = '0';
            }
        });
    });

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

    const deleteForms = document.querySelectorAll('[data-media-delete]');
    if (deleteForms.length) {
        const overlay = document.createElement('div');
        overlay.className = 'media-confirm-overlay';
        overlay.hidden = true;
        overlay.innerHTML = `
            <section class="media-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="media-confirm-title" aria-describedby="media-confirm-description">
                <span class="media-confirm-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3m3 0-.8 13H6.8L6 7m3 4v5m6-5v5"/></svg>
                </span>
                <h2 id="media-confirm-title">حذف رسانه</h2>
                <p id="media-confirm-description" aria-live="polite">این فایل برای همیشه از کتابخانه رسانه حذف شود؟</p>
                <div class="media-confirm-actions">
                    <button type="button" class="media-confirm-cancel">انصراف</button>
                    <button type="button" class="media-confirm-accept">بله، حذف شود</button>
                </div>
            </section>`;
        document.body.append(overlay);
        const cancelButton = overlay.querySelector('.media-confirm-cancel');
        const acceptButton = overlay.querySelector('.media-confirm-accept');
        const description = overlay.querySelector('#media-confirm-description');
        const defaultDescription = description.textContent;
        let activeForm = null;
        let previousFocus = null;
        const closeDialog = () => {
            overlay.hidden = true;
            activeForm = null;
            if (previousFocus?.isConnected) previousFocus.focus();
        };
        const openDialog = form => {
            activeForm = form;
            description.textContent = defaultDescription;
            description.classList.remove('is-error');
            previousFocus = document.activeElement;
            overlay.hidden = false;
            cancelButton.focus();
        };
        deleteForms.forEach(deleteForm => {
            deleteForm.addEventListener('submit', event => {
                if (deleteForm.dataset.confirmed === '1') {
                    deleteForm.dataset.confirmed = '0';
                    return;
                }
                event.preventDefault();
                openDialog(deleteForm);
            });
        });
        cancelButton.addEventListener('click', closeDialog);
        overlay.addEventListener('click', event => {
            if (event.target === overlay) closeDialog();
        });
        overlay.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeDialog();
            } else if (event.key === 'Tab') {
                event.preventDefault();
                (document.activeElement === cancelButton ? acceptButton : cancelButton).focus();
            }
        });
        acceptButton.addEventListener('click', async () => {
            if (!activeForm) return;
            const form = activeForm;
            const button = form.querySelector('button[type="submit"]');
            acceptButton.disabled = true;
            acceptButton.textContent = 'در حال حذف…';
            if (button) { button.disabled = true; window.cmsAdminSaveState?.(button, 'saving'); }
            try {
                const result = await sendAjax(form, button);
                window.cmsAdminSaveState?.(button, 'success');
                const card = form.closest('.media-card');
                const wasVideo = !!card?.querySelector('video');
                card?.remove();
                const total = document.querySelector('.media-total-count');
                if (total) {
                    const current = Number((total.textContent.match(/[0-9,]+/) || ['0'])[0].replace(/,/g, '')) || 0;
                    total.textContent = new Intl.NumberFormat('fa-IR').format(Math.max(0, current - 1)) + ' فایل مطابق فیلتر';
                }
                const count = document.querySelector(wasVideo ? '.media-count-videos strong' : '.media-count-images strong');
                if (count) {
                    const current = Number(count.textContent.replace(/[^0-9]/g, '')) || 0;
                    count.textContent = new Intl.NumberFormat('fa-IR').format(Math.max(0, current - 1));
                }
                closeDialog();
                const message = document.querySelector('[data-media-operation-status]');
                if (message) { message.textContent = result.message || 'رسانه حذف شد.'; message.hidden = false; }
            } catch (deleteError) {
                const message = deleteError instanceof Error ? deleteError.message : 'حذف رسانه انجام نشد.';
                window.cmsAdminSaveState?.(button, 'error', message);
                description.textContent = message;
                description.classList.add('is-error');
                acceptButton.textContent = 'تلاش دوباره';
            } finally {
                acceptButton.disabled = false;
                acceptButton.textContent = 'بله، حذف شود';
                if (button) button.disabled = false;
            }
        });
    }
})();
