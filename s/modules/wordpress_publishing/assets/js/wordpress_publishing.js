document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('wp-publishing-form');
    if (!form) return;
    let wizardInitialized = false;
    const button = document.getElementById('topbar-publish-button');
    const languageSelect = form.elements.namedItem('language');
    const customLanguage = form.elements.namedItem('language_custom');
    const result = document.getElementById('wp-publishing-result');
    const logoInput = form.elements.namedItem('brand_logo');
    const logoPreview = document.getElementById('wp-brand-logo-preview');
    let removeLogoRequested = false;
    if (logoInput && logoPreview) {
        logoInput.addEventListener('change', () => {
            const file = logoInput.files && logoInput.files[0];
            if (!file) return;
            if (!['image/png','image/jpeg','image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) {
                logoInput.value = '';
                return;
            }
            removeLogoRequested = false;
            if (logoPreview.dataset.objectUrl) URL.revokeObjectURL(logoPreview.dataset.objectUrl);
            logoPreview.dataset.objectUrl = URL.createObjectURL(file);
            logoPreview.src = logoPreview.dataset.objectUrl;
            logoPreview.hidden = false;
            logoPreview.style.display = 'block';
            const addLabel = logoPreview.closest('.wp-logo-add');
            if (addLabel) {
                addLabel.classList.add('has-logo');
                const completion = document.getElementById('wp-logo-completion');
                if (completion) completion.hidden = false;
                const hint = addLabel.querySelector('.wp-logo-hint');
                if (hint) hint.textContent = 'بارگذاری انجام شد';
            }
            updateSetupProgress();
            updateWizard();
            if (settingsLoaded) scheduleAutoSave(true);
        });
        const removeButton = document.querySelector('#wp-wizard-logo .wp-logo-remove');
        removeButton?.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            removeLogoRequested = true;
            logoInput.value = '';
            if (logoPreview.dataset.objectUrl) {
                URL.revokeObjectURL(logoPreview.dataset.objectUrl);
                delete logoPreview.dataset.objectUrl;
            }
            logoPreview.removeAttribute('src');
            logoPreview.hidden = true;
            logoPreview.style.display = 'none';
            const addLabel = logoPreview.closest('.wp-logo-add');
            addLabel?.classList.remove('has-logo');
            const hint = addLabel?.querySelector('.wp-logo-hint');
            if (hint) hint.textContent = 'بارگذاری لوگو';
            const completion = document.getElementById('wp-logo-completion');
            if (completion) completion.hidden = true;
            updateSetupProgress();
            updateWizard();
            scheduleAutoSave(true);
        });
    }


    const fields = ['site_topic', 'site_description', 'keywords', 'language', 'language_custom', 'brand_name', 'target_audience', 'external_link_sites', 'content_tone', 'writing_style', 'content_depth', 'content_format', 'brand_voice', 'marketing_intensity', 'content_preferences', 'content_avoid', 'content_frequency'];

    const externalSitesInput = document.getElementById('wp-external-site-input');
    const externalSitesTags = document.getElementById('wp-external-sites-tags');
    const externalSitesHidden = document.getElementById('wp-external-link-sites');
    let externalSites = [];

    function normalizeExternalSite(raw) {
        let value = String(raw || '').trim().replace(/[<>]/g, '');
        if (!value) return '';
        if (!/^https?:\/\//i.test(value)) value = 'https://' + value;
        try {
            const url = new URL(value);
            if (!['http:', 'https:'].includes(url.protocol) || !url.hostname.includes('.')) return '';
            url.hash = '';
            url.hostname = url.hostname.toLowerCase();
            return url.origin + url.pathname.replace(/\/+$/, '') + url.search;
        } catch (_) { return ''; }
    }

    function renderExternalSites() {
        if (!externalSitesTags || !externalSitesHidden) return;
        externalSitesHidden.value = JSON.stringify(externalSites);
        externalSitesTags.replaceChildren();
        externalSites.forEach((site, index) => {
            const tag = document.createElement('span');
            tag.className = 'wp-external-site-tag';
            const label = document.createElement('span');
            label.textContent = new URL(site).hostname.replace(/^www\./i, '');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'wp-external-site-remove';
            remove.textContent = '×';
            remove.setAttribute('aria-label', 'حذف ' + label.textContent);
            remove.addEventListener('click', () => {
                externalSites.splice(index, 1);
                renderExternalSites();
                externalSitesHidden.dispatchEvent(new Event('input', { bubbles: true }));
            });
            tag.append(label, remove);
            externalSitesTags.appendChild(tag);
        });
    }

    function addExternalSites(raw) {
        const parts = String(raw || '').split(/[\n\r,،;؛\s]+/).filter(Boolean);
        let changed = false;
        parts.forEach(part => {
            const site = normalizeExternalSite(part);
            if (site && !externalSites.includes(site)) {
                externalSites.push(site);
                changed = true;
            }
        });
        renderExternalSites();
        if (changed && settingsLoaded && externalSitesHidden) {
            externalSitesHidden.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    if (externalSitesInput) {
        externalSitesInput.addEventListener('keydown', event => {
            if (['Enter', ' ', ','].includes(event.key)) {
                event.preventDefault();
                addExternalSites(externalSitesInput.value);
                externalSitesInput.value = '';
            }
        });
        externalSitesInput.addEventListener('paste', event => {
            const pasted = event.clipboardData?.getData('text') || '';
            if (pasted) {
                event.preventDefault();
                addExternalSites(pasted);
                externalSitesInput.value = '';
            }
        });
        externalSitesInput.addEventListener('blur', () => {
            if (externalSitesInput.value.trim()) {
                addExternalSites(externalSitesInput.value);
                externalSitesInput.value = '';
            }
        });
    }

    // Required fields currently present in the 7-step wizard.
    // Optional fields (external links and custom instructions) do not block completion.
    const progressFields = [
        ['brand_name', 'language', 'site_topic', 'site_description', 'keywords'],
        ['target_audience', 'content_tone', 'content_depth', 'content_format', 'brand_voice', 'marketing_intensity', 'image_style'],
        ['fact_uncertainty', 'statistics_sources', 'faq_section', 'language_mixing', 'emoji_usage', 'competitor_compare', 'sales_cta', 'other_brands', 'offtopic_content', 'product_visual_accuracy', 'people_in_images']
    ];
    const progressFill = document.getElementById('wp-setup-progress-fill');
    const progressPercent = document.getElementById('wp-setup-progress-percent');
    const progressTitle = document.getElementById('wp-setup-progress-title');
    const progressHint = document.getElementById('wp-setup-progress-hint');
    const autoSaveState = document.getElementById('wp-auto-save-state');
    const saveStatus = document.getElementById('wp-settings-save-status');
    let settingsLoaded = false;
    let saveTimer = null;
    let saveInFlight = false;
    let saveQueued = false;
    let lastSavedPayload = '';

    function fieldIsComplete(name) {
        const field = form.elements.namedItem(name);
        if (!field) return false;
        if (name === 'language') return field.value !== '' && (field.value !== 'other' || Boolean(String(form.elements.namedItem('language_custom')?.value || '').trim()));
        return Boolean(String(field.value || '').trim());
    }

    let levelOneKnowledgeProgress = { imageCount: 0, namedCount: 0 };
    let companyImageCount = 0;
    document.addEventListener('wp-level-one-knowledge-progress', event => {
        levelOneKnowledgeProgress = event.detail || levelOneKnowledgeProgress;
        updateSetupProgress();
    });

    function updateSetupProgress() {
        // Wait until settings and both image collections are loaded to avoid a
        // temporary zero/partial percentage during the initial page render.
        if (!wizardInitialized) return;
        const completed = progressFields.map(group => group.filter(field => fieldIsComplete(field)).length);
        const logoComplete = Boolean(logoPreview && logoPreview.closest('.wp-logo-add')?.classList.contains('has-logo'));
        const imageCount = Math.max(0, Number(levelOneKnowledgeProgress.imageCount) || 0);
        const namedCount = Math.max(0, Number(levelOneKnowledgeProgress.namedCount) || 0);
        const companyCount = Math.max(0, Number(companyImageCount) || 0);

        // Overall progress counts every required current form field and required asset:
        // 5 base fields + 7 profile fields + 11 rules + 25 product images
        // + 25 product names + 10 company images + 1 logo = 84 units.
        const totalUnits = progressFields.reduce((sum, group) => sum + group.length, 0) + 25 + 25 + 10 + 1;
        const completedUnits = completed.reduce((sum, count) => sum + count, 0)
            + Math.min(imageCount, 25)
            + Math.min(namedCount, 25)
            + Math.min(companyCount, 10)
            + (logoComplete ? 1 : 0);
        const percent = Math.min(100, Math.round((completedUnits / totalUnits) * 100));

        if (progressFill) progressFill.style.width = percent + '%';
        const spark = document.querySelector('.wp-setup-progress-spark');
        if (spark) spark.style.left = percent + '%';
        if (progressPercent) progressPercent.textContent = percent.toLocaleString('fa-IR') + '٪';

        // Keep the existing three profile-level milestones and their thresholds.
        const levelComplete = [
            completed[0] === progressFields[0].length && logoComplete && imageCount >= 10 && namedCount >= 10,
            completed[1] === progressFields[1].length && imageCount >= 20 && namedCount >= 20,
            completed[2] === progressFields[2].length && imageCount >= 30 && namedCount >= 30
        ];
        const activeLevel = levelComplete.findIndex(done => !done);
        const level = activeLevel === -1 ? 2 : activeLevel;
        document.querySelectorAll('[data-progress-milestone]').forEach((node, index) => {
            node.classList.toggle('is-complete', Boolean(levelComplete[index]));
            node.classList.toggle('is-current', index === level && !levelComplete[index]);
        });
        if (progressTitle) progressTitle.textContent = percent === 100 ? 'پروفایل کسب‌وکار شما کامل شد!' : level === 0 ? 'اطلاعات پایه را تکمیل کن' : level === 1 ? 'سبک محتوای برند را مشخص کن' : 'ترجیحات تکمیلی محتوا را بنویس';
        if (progressHint) {
            progressHint.textContent = percent === 100
                ? 'همه اطلاعات و تصاویر موردنیاز تکمیل شده است'
                : completedUnits.toLocaleString('fa-IR') + ' از ' + totalUnits.toLocaleString('fa-IR') + ' مورد تکمیل شده';
        }
    }

    function setAutoSaveState(message, state) {
        if (autoSaveState) {
            autoSaveState.textContent = message;
            autoSaveState.className = 'wp-auto-save-state' + (state ? ' is-' + state : '');
        }
        if (saveStatus) {
            saveStatus.textContent = message;
            saveStatus.className = 'wp-settings-save-status' + (state ? ' is-' + state : '');
        }
    }

    async function saveSettingsAutomatically() {
        if (!settingsLoaded) return;
        if (saveInFlight) { saveQueued = true; return; }
        const formData = new FormData(form);
        const removeLogoInThisRequest = removeLogoRequested;
        if (removeLogoInThisRequest) formData.set('remove_brand_logo', '1');
        const payload = Array.from(formData.entries()).filter(([key, value]) => key !== 'csrf_token' && typeof value === 'string').map(([key, value]) => key + '=' + value).join('&');
        const logo = form.elements.namedItem('brand_logo');
        const logoFile = logo && logo.files && logo.files[0];
        const signature = payload + (logoFile ? '|logo:' + logoFile.name + ':' + logoFile.size + ':' + logoFile.lastModified : '');
        if (signature === lastSavedPayload && !logoFile) return;
        saveInFlight = true;
        setAutoSaveState('در حال ذخیره…', 'saving');
        try {
            const response = await fetch(form.dataset.settingsEndpoint, { method: 'POST', body: formData, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            const data = await readJsonResponse(response, 'ذخیره خودکار');
            if (!response.ok || !data.success) throw new Error(data.message || 'ذخیره خودکار انجام نشد.');
            lastSavedPayload = signature;
            if (removeLogoInThisRequest) removeLogoRequested = false;
            // Do not clear a logo selected while an earlier autosave request was in flight.
            if (logoFile && logo && logo.files && logo.files[0] === logoFile) {
                logo.value = '';
            }
            setAutoSaveState('همه تغییرات ذخیره شد', 'success');
        } catch (error) {
            setAutoSaveState(error.message || 'ذخیره انجام نشد', 'error');
        } finally {
            saveInFlight = false;
            if (saveQueued) {
                saveQueued = false;
                saveSettingsAutomatically();
            }
        }
    }

    function scheduleAutoSave(immediate) {
        if (!settingsLoaded) return;
        clearTimeout(saveTimer);
        if (immediate) saveSettingsAutomatically();
        else {
            setAutoSaveState('تغییرات در انتظار ذخیره…', 'pending');
            saveTimer = setTimeout(saveSettingsAutomatically, 650);
        }
    }

    form.addEventListener('input', event => {
        if (event.target && event.target.name !== 'csrf_token') {
            updateSetupProgress();
            scheduleAutoSave(false);
        }
    });
    form.addEventListener('change', event => {
        if (event.target && event.target.name !== 'csrf_token') {
            updateSetupProgress();
            scheduleAutoSave(true);
        }
    });
    updateSetupProgress();


    async function readJsonResponse(response, phase) {
        const raw = await response.text();
        try {
            return JSON.parse(raw);
        } catch (_) {
            const readable = raw.replace(/<br\s*\/?\s*>/gi, '\n')
                .replace(/<\/?b\s*>/gi, '')
                .replace(/<[^>]*>/g, ' ')
                .replace(/&nbsp;/gi, ' ')
                .replace(/&amp;/gi, '&')
                .replace(/\s+/g, ' ')
                .trim()
                .slice(0, 700);
            throw new Error(phase + ' پاسخ JSON معتبر نداد. خطای سرور: ' + (readable || 'پاسخ خالی'));
        }
    }

    function updateCustomLanguage() {
        const isCustom = languageSelect && languageSelect.value === 'other';
        if (customLanguage) {
            customLanguage.hidden = !isCustom;
            customLanguage.required = Boolean(isCustom);
        }
    }
    if (languageSelect) languageSelect.addEventListener('change', updateCustomLanguage);
    updateCustomLanguage();

    // Server-side settings are authoritative and persist across browsers/devices.
    fetch(form.dataset.settingsEndpoint, { credentials: 'same-origin', cache: 'no-store' })
        .then(async response => {
            const data = await readJsonResponse(response, 'بارگذاری تنظیمات');
            if (!response.ok || !data.success || !data.settings) {
                throw new Error('HTTP ' + response.status + ' — ' + (data.message || 'پاسخ سرور فاقد تنظیمات معتبر است.'));
            }
            return data;
        })
        .then(data => {
            fields.forEach(name => {
                const el = form.elements.namedItem(name);
                if (!el) return;
                if (name === 'language') {
                    const optionExists = Array.from(el.options).some(option => option.value === data.settings.language);
                    if (optionExists) {
                        el.value = data.settings.language;
                    } else {
                        el.value = 'other';
                        if (customLanguage) customLanguage.value = data.settings.language || '';
                    }
                } else if (name === 'language_custom') {
                    if (data.settings.language_custom) el.value = data.settings.language_custom;
                } else if (typeof data.settings[name] === 'string') {
                    el.value = data.settings[name];
                }
            });
            const profileDetails = data.settings.profile_details && typeof data.settings.profile_details === 'string'
                ? (() => { try { return JSON.parse(data.settings.profile_details); } catch (_) { return {}; } })()
                : (data.settings.profile_details || {});
            Object.entries(profileDetails).forEach(([name, value]) => {
                const el = form.elements.namedItem(name);
                // Browsers prohibit restoring a file input's value from JavaScript.
                if (el && el.type !== 'file' && typeof value === 'string') el.value = value;
            });
            let savedExternalSites = profileDetails.external_link_sites || [];
            if (typeof savedExternalSites === 'string') {
                try { savedExternalSites = JSON.parse(savedExternalSites); } catch (_) { savedExternalSites = []; }
            }
            externalSites = Array.isArray(savedExternalSites)
                ? savedExternalSites.map(normalizeExternalSite).filter((site, index, all) => site && all.indexOf(site) === index)
                : [];
            renderExternalSites();
            if (logoPreview && data.settings.brand_logo_data_url && !(logoInput && logoInput.files && logoInput.files[0])) {
                logoPreview.src = data.settings.brand_logo_data_url;
                logoPreview.hidden = false;
                logoPreview.style.display = 'block';
                const addLabel = logoPreview.closest('.wp-logo-add');
                addLabel?.classList.add('has-logo');
                const hint = addLabel?.querySelector('.wp-logo-hint');
                if (hint) hint.textContent = 'بارگذاری انجام شد';
            }
            updateCustomLanguage();
            updateMediaUsage();
            settingsLoaded = true;
            wizardDataReady.settings = true;
            updateWizard();
            initializeWizardStep();
            updateWizard();
            // Persist a logo removal or a newly selected logo if it happened during settings load.
            if (removeLogoRequested || (logoInput && logoInput.files && logoInput.files[0])) scheduleAutoSave(true);
            updateSetupProgress();
            setAutoSaveState('اطلاعات ذخیره‌شده بارگذاری شد', 'success');
            // Refresh the profile-level indicator after saved settings populate the form.
            document.getElementById('wp-publishing-form')?.dispatchEvent(new Event('input', { bubbles: true }));
            try {
                if (sessionStorage.getItem('wp_auto_publish_after_navigation') === '1') {
                    sessionStorage.removeItem('wp_auto_publish_after_navigation');
                    window.setTimeout(() => form.requestSubmit(), 0);
                }
            } catch (_) {}
        })
        .catch(error => {
            try { sessionStorage.removeItem('wp_auto_publish_after_navigation'); } catch (_) {}
            result.hidden = false;
            result.className = 'wp-publishing-result is-error';
            result.textContent = 'خطای بارگذاری تنظیمات: ' + (error && error.message ? error.message : String(error));
            console.error('[WordPress publishing settings load]', error);
        });

    document.querySelectorAll('.wp-profile-expand').forEach(expander => {
        expander.addEventListener('click', () => {
            const target = document.getElementById(expander.getAttribute('aria-controls'));
            if (!target) return;
            const opening = target.hidden;
            target.hidden = !opening;
            expander.setAttribute('aria-expanded', opening ? 'true' : 'false');
            const icon = expander.querySelector('.wp-profile-expand-icon');
            if (icon) icon.textContent = opening ? '−' : '＋';
            if (expander.getAttribute('aria-controls') === 'wp-profile-extra') {
                const nextStep = document.querySelector('.wp-profile-expand-secondary');
                if (nextStep) nextStep.hidden = !opening;
            }
        });
    });

    // Per-site knowledge base: upload, list, and remove extracted documents.
    const knowledgeInput = document.getElementById('wp-knowledge-files');
    const dropzone = document.getElementById('wp-knowledge-dropzone');
    const knowledgeList = document.getElementById('wp-knowledge-list');
    const knowledgeStatus = document.getElementById('wp-knowledge-upload-status');
    const knowledgeEndpoint = 'modules/knowledge_base/documents.php';
    const csrfInput = form.elements.namedItem('csrf_token');

    function showKnowledgeStatus(message, isError) {
        if (!knowledgeStatus) return;
        knowledgeStatus.hidden = false;
        knowledgeStatus.className = 'wp-knowledge-status' + (isError ? ' is-error' : ' is-success');
        knowledgeStatus.textContent = message;
    }

    async function loadKnowledgeDocuments() {
        if (!knowledgeList) return;
        try {
            const response = await fetch(knowledgeEndpoint, { credentials: 'same-origin', cache: 'no-store' });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'فهرست فایل‌ها بارگذاری نشد.');
            knowledgeList.replaceChildren();
            if (!data.documents || data.documents.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'wp-knowledge-empty';
                empty.textContent = 'هنوز فایلی به پایگاه دانش اضافه نشده است.';
                knowledgeList.appendChild(empty);
                return;
            }
            data.documents.forEach(function (doc) {
                const item = document.createElement('div');
                item.className = 'wp-knowledge-file';
                const info = document.createElement('div');
                info.className = 'wp-knowledge-file-info';
                const name = document.createElement('strong');
                name.textContent = doc.file_name;
                const meta = document.createElement('small');
                const kb = Math.max(1, Math.round(Number(doc.file_size || 0) / 1024));
                meta.textContent = String(doc.file_type || '').toUpperCase() + ' · ' + kb + ' KB · ' + Number(doc.text_length || 0).toLocaleString('fa-IR') + ' نویسه استخراج‌شده';
                info.append(name, meta);
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'wp-knowledge-remove';
                remove.textContent = 'حذف';
                remove.setAttribute('aria-label', 'حذف ' + doc.file_name);
                remove.addEventListener('click', async function () {
                    if (!(await window.appConfirm('فایل «' + doc.file_name + '» از پایگاه دانش حذف شود؟'))) return;
                    remove.disabled = true;
                    const body = new FormData();
                    body.append('csrf_token', csrfInput ? csrfInput.value : '');
                    body.append('action', 'delete');
                    body.append('document_id', String(doc.id));
                    try {
                        const res = await fetch(knowledgeEndpoint, { method: 'POST', body, credentials: 'same-origin' });
                        const resultData = await res.json();
                        if (!res.ok || !resultData.success) throw new Error(resultData.message || 'حذف فایل انجام نشد.');
                        showKnowledgeStatus(resultData.message, false);
                        await loadKnowledgeDocuments();
                    } catch (error) {
                        showKnowledgeStatus(error.message || 'حذف فایل ناموفق بود.', true);
                        remove.disabled = false;
                    }
                });
                item.append(info, remove);
                knowledgeList.appendChild(item);
            });
        } catch (error) {
            knowledgeList.replaceChildren();
            const msg = document.createElement('p');
            msg.className = 'wp-knowledge-empty is-error';
            msg.textContent = error.message || 'فهرست پایگاه دانش بارگذاری نشد.';
            knowledgeList.appendChild(msg);
        }
    }

    async function uploadKnowledgeFiles(fileList) {
        const files = Array.from(fileList || []);
        if (!files.length) return;
        if (files.length > 5) {
            showKnowledgeStatus('در هر بار حداکثر ۵ فایل انتخاب کنید.', true);
            if (knowledgeInput) knowledgeInput.value = '';
            return;
        }
        const body = new FormData();
        body.append('csrf_token', csrfInput ? csrfInput.value : '');
        body.append('action', 'upload');
        files.forEach(file => body.append('knowledge_files[]', file));
        if (dropzone) dropzone.classList.add('is-uploading');
        showKnowledgeStatus('در حال بررسی فرمت، استخراج متن و ذخیره فایل در پوشه پایگاه دانش…', false);
        try {
            const response = await fetch(knowledgeEndpoint, { method: 'POST', body, credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok || !data.success) {
                const details = (data.results || []).map(item => item.name + ': ' + item.message).join(' | ');
                throw new Error(details || data.message || 'بارگذاری فایل ناموفق بود.');
            }
            const details = (data.results || []).map(item => (item.success ? '✓ ' : '✗ ') + item.name + ': ' + item.message).join('؛ ');
            showKnowledgeStatus((data.message || 'پردازش انجام شد.') + (details ? ' ' + details : ''), (data.results || []).some(item => !item.success));
            await loadKnowledgeDocuments();
        } catch (error) {
            showKnowledgeStatus(error.message || 'بارگذاری فایل ناموفق بود.', true);
        } finally {
            if (dropzone) dropzone.classList.remove('is-uploading');
            if (knowledgeInput) knowledgeInput.value = '';
        }
    }

    if (knowledgeInput && dropzone) {
        dropzone.addEventListener('click', () => knowledgeInput.click());
        dropzone.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                knowledgeInput.click();
            }
        });
        knowledgeInput.addEventListener('change', () => uploadKnowledgeFiles(knowledgeInput.files));
        ['dragenter', 'dragover'].forEach(type => dropzone.addEventListener(type, event => {
            event.preventDefault();
            dropzone.classList.add('is-dragging');
        }));
        ['dragleave', 'drop'].forEach(type => dropzone.addEventListener(type, event => {
            event.preventDefault();
            dropzone.classList.remove('is-dragging');
        }));
        dropzone.addEventListener('drop', event => uploadKnowledgeFiles(event.dataTransfer ? event.dataTransfer.files : []));
        loadKnowledgeDocuments();
    }

    const modal = document.getElementById('wp-publish-modal');
    const modalClose = document.getElementById('wp-publish-close');
    const modalDone = document.getElementById('wp-publish-done');
    const modalSubtitle = document.getElementById('wp-publish-modal-subtitle');
    const percentLabel = document.getElementById('wp-publish-percent');
    const progressLabel = document.getElementById('wp-publish-progress-label');
    const progressBar = document.getElementById('wp-publish-progress-bar');
    const stepsList = document.getElementById('wp-publish-steps');
    const finalResult = document.getElementById('wp-publish-final-result');
    const topbarStatus = document.getElementById('topbar-publish-status');
    const stepLabels = ['ذخیره تنظیمات', 'انتشار مقاله آزمایشی وردپرس', 'ساخت کپشن آزمایشی', 'آماده‌سازی تصویر آزمایشی', 'انتشار آزمایشی اینستاگرام', 'ارسال به تلگرام', 'ارسال به ایتا', 'ارسال به بله', 'ارسال به روبیکا'];
    let activeStep = -1;
    let finished = false;

    function setTopbarStatus(text, state) {
        if (!topbarStatus) return;
        topbarStatus.textContent = text;
        topbarStatus.className = 'environment publish-status' + (state ? ' is-' + state : '');
    }
    function setProgress(value, label) {
        const safe = Math.max(0, Math.min(100, value));
        if (percentLabel) percentLabel.textContent = safe.toLocaleString('fa-IR') + '٪';
        if (progressBar) progressBar.style.width = safe + '%';
        if (progressLabel) progressLabel.textContent = label || '';
    }
    function updateStep(index, state, message) {
        const item = stepsList && stepsList.querySelector('[data-publish-step="' + index + '"]');
        if (!item) return;
        item.classList.remove('is-active', 'is-success', 'is-error');
        if (state) item.classList.add('is-' + state);
        const icon = item.querySelector('.wp-publish-step-icon');
        const status = item.querySelector('em');
        if (icon) icon.textContent = state === 'success' ? '✓' : state === 'error' ? '×' : String(index + 1);
        if (status) status.textContent = message || (state === 'active' ? 'در حال اجرا' : state === 'success' ? 'موفق' : state === 'error' ? 'ناموفق' : 'در انتظار');
    }
    function beginStep(index) {
        activeStep = index;
        updateStep(index, 'active', 'در حال اجرا');
        setProgress((index / stepLabels.length) * 100, stepLabels[index]);
        setTopbarStatus('مرحله ' + (index + 1).toLocaleString('fa-IR') + ' از ' + stepLabels.length.toLocaleString('fa-IR'), 'working');
        if (result) {
            result.hidden = false;
            result.className = 'wp-publishing-result';
            result.textContent = 'مرحله ' + (index + 1).toLocaleString('fa-IR') + ' از ' + stepLabels.length.toLocaleString('fa-IR') + ': ' + stepLabels[index] + '…';
        }
    }
    function completeStep(index, message) {
        updateStep(index, 'success', message || 'موفق');
        setProgress(((index + 1) / stepLabels.length) * 100, stepLabels[index]);
        if (index < 4) updateStep(index + 1, 'active', 'در حال اجرا');
        setTopbarStatus('مرحله ' + Math.min(index + 2, stepLabels.length).toLocaleString('fa-IR') + ' از ' + stepLabels.length.toLocaleString('fa-IR'), 'working');
    }
    function showModal() {
        if (!modal) return;
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }
    function hideModal() {
        if (!finished || !modal) return;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }
    if (modalClose) modalClose.addEventListener('click', hideModal);
    if (modalDone) modalDone.addEventListener('click', hideModal);
    if (modal) modal.querySelectorAll('[data-close-publish-modal]').forEach(el => el.addEventListener('click', hideModal));

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (button.disabled) return;
        if (!form.reportValidity()) {
            result.hidden = false;
            result.className = 'wp-publishing-result is-error';
            result.textContent = 'لطفاً فیلدهای الزامی را کامل کنید.';
            setTopbarStatus('اطلاعات ناقص است', 'error');
            return;
        }
        const formData = new FormData(form);
        button.disabled = true;
        button.textContent = 'در حال انتشار…';
        finished = false;
        activeStep = -1;
        if (stepsList) stepsList.querySelectorAll('li').forEach((item, index) => {
            item.classList.remove('is-active', 'is-success', 'is-error');
            const icon = item.querySelector('.wp-publish-step-icon');
            const status = item.querySelector('em');
            if (icon) icon.textContent = String(index + 1);
            if (status) status.textContent = 'در انتظار';
        });
        if (finalResult) { finalResult.hidden = true; finalResult.textContent = ''; finalResult.className = 'wp-publish-final-result'; }
        if (modalDone) modalDone.hidden = true;
        if (modalClose) modalClose.disabled = true;
        if (modalSubtitle) modalSubtitle.textContent = 'حالت آزمایشی فعال است؛ متن و تصویر با هوش مصنوعی تولید نمی‌شوند.';
        setProgress(0, 'آماده‌سازی');
        showModal();
        let articlePublished = false;
        let instagramPublished = false;
        let article = null;
        let linkedData = null;
        const token = csrfInput ? csrfInput.value : '';
        try {
            beginStep(0);
            const saveResponse = await fetch(form.dataset.settingsEndpoint, { method: 'POST', body: formData, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            const saveData = await readJsonResponse(saveResponse, 'ذخیره تنظیمات');
            if (!saveResponse.ok || !saveData.success) throw new Error(saveData.message || 'ذخیره تنظیمات سایت ناموفق بود.');
            completeStep(0, 'ذخیره شد');

            beginStep(1);
            const articleResponse = await fetch(form.dataset.endpoint, { method: 'POST', body: formData, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            article = await readJsonResponse(articleResponse, 'انتشار مقاله وردپرس');
            if (!articleResponse.ok || !article.success) throw new Error(article.message || 'انتشار مقاله وردپرس ناموفق بود.');
            if (!article.post_id || !article.url) throw new Error('مقاله منتشر شد اما شناسه یا لینک آن برای اتصال به اینستاگرام برنگشت.');
            articlePublished = true;
            completeStep(1, 'منتشر شد');

            beginStep(2);
            // Allow local testing. Instagram can publish, but localhost links are only usable on this computer.
            const captionResponse = await fetch('modules/instagram_connect/generate_caption.php', { method: 'POST', body: new URLSearchParams({ _csrf_token: token, article_title: article.title || '', article_excerpt: article.content_excerpt || '', article_url: article.url }), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            const captionData = await readJsonResponse(captionResponse, 'تولید کپشن اینستاگرام');
            if (!captionResponse.ok || !captionData.success) throw new Error('مقاله منتشر شد، اما ساخت کپشن اینستاگرام ناموفق بود: ' + (captionData.message || 'خطای نامشخص'));
            if (!captionData.caption.includes(article.url)) {
                const tagIndex = captionData.caption.indexOf('#');
                const body = tagIndex >= 0 ? captionData.caption.slice(0, tagIndex).trim() : captionData.caption.trim();
                const tags = tagIndex >= 0 ? captionData.caption.slice(tagIndex).trim() : '';
                captionData.caption = body + '\nمشاهده ادامه مقاله 👇\n' + article.url + (tags ? '\n\n' + tags : '');
            }
            completeStep(2, 'آماده شد');

            beginStep(3);
            if (!article.image_url) throw new Error('تصویر اصلی در وردپرس ساخته نشد؛ برای جلوگیری از تولید تصویر دوم و انتشار پست بدون هماهنگی، انتشار اینستاگرام متوقف شد.');
            const imageResponse = await fetch('modules/instagram_connect/generate_image.php', { method: 'POST', body: new URLSearchParams({ _csrf_token: token, source_image_url: article.image_url }), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            const imageData = await readJsonResponse(imageResponse, 'تولید تصویر اینستاگرام');
            if (!imageResponse.ok || !imageData.success) throw new Error('مقاله منتشر شد، اما آماده‌سازی نسخه اینستاگرام از تصویر اصلی ناموفق بود: ' + (imageData.message || 'خطای نامشخص'));
            completeStep(3, 'آماده شد');

            beginStep(4);
            const linkedBody = new URLSearchParams({ csrf_token: token, article_id: String(article.post_id), article_url: article.url, article_title: article.title || '', caption: captionData.caption, media_id: imageData.media_id, image_url: imageData.media_url || '' });
            const linkedResponse = await fetch('modules/instagram_connect/publish_linked.php', { method: 'POST', body: linkedBody, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            linkedData = await readJsonResponse(linkedResponse, 'انتشار پست اینستاگرام');
            if (!linkedResponse.ok || !linkedData.success) throw new Error('مقاله منتشر شد، اما انتشار اینستاگرام ناموفق بود: ' + (linkedData.message || 'خطای نامشخص'));
            instagramPublished = true;
            completeStep(4, 'ارسال شد');

            beginStep(5);
            const messengerResponse = await fetch('modules/wordpress_publishing/publish_messengers.php', {
                method: 'POST',
                body: new URLSearchParams({
                    csrf_token: token,
                    article_title: article.title || '',
                    article_url: article.url,
                    image_url: article.image_url || ''
                }),
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            const messengerData = await readJsonResponse(messengerResponse, 'انتشار در پیام‌رسان‌ها');
            const messengerPlatforms = [
                { key: 'telegram', label: 'تلگرام', step: 5 },
                { key: 'eitaa', label: 'ایتا', step: 6 },
                { key: 'bale', label: 'بله', step: 7 },
                { key: 'rubika', label: 'روبیکا', step: 8 }
            ];
            if (!messengerResponse.ok || !messengerData.results) {
                const message = messengerData.message || 'ارسال به پیام‌رسان‌ها ناموفق بود.';
                messengerPlatforms.forEach(platform => updateStep(platform.step, 'error', 'ناموفق'));
                throw new Error(message);
            }
            let allMessengersSucceeded = true;
            messengerPlatforms.forEach(platform => {
                const item = messengerData.results[platform.key] || { ok: false, message: 'نتیجه‌ای دریافت نشد.' };
                if (item.ok) {
                    updateStep(platform.step, 'success', 'ارسال شد');
                } else {
                    allMessengersSucceeded = false;
                    updateStep(platform.step, 'error', 'ناموفق');
                }
                setProgress(((platform.step + 1) / stepLabels.length) * 100, platform.label + ': ' + (item.ok ? 'ارسال شد' : 'ناموفق'));
            });
            setProgress(100, 'عملیات کامل شد');
            const overallSuccess = allMessengersSucceeded;
            if (modalSubtitle) modalSubtitle.textContent = overallSuccess
                ? 'انتشار آزمایشی مقاله و همه شبکه‌های انتخاب‌شده موفق بود.'
                : 'انتشار آزمایشی مقاله و اینستاگرام انجام شد؛ نتیجه هر پیام‌رسان را در فهرست زیر ببینید.';

            function appendPublicationSummary(container) {
                container.replaceChildren();
                const heading = document.createElement('strong');
                heading.textContent = overallSuccess
                    ? 'انتشار آزمایشی مقاله، اینستاگرام و هر چهار پیام‌رسان موفق بود.'
                    : 'انتشار آزمایشی مقاله و اینستاگرام انجام شد؛ بعضی پیام‌رسان‌ها ناموفق بودند.';
                container.appendChild(heading);
                const articleLink = document.createElement('a');
                articleLink.href = article.url; articleLink.target = '_blank'; articleLink.rel = 'noopener noreferrer';
                articleLink.textContent = 'مشاهده مقاله وردپرس'; container.appendChild(articleLink);
                if (linkedData.instagram_url) {
                    const igLink = document.createElement('a'); igLink.href = linkedData.instagram_url;
                    igLink.target = '_blank'; igLink.rel = 'noopener noreferrer';
                    igLink.textContent = 'مشاهده پست اینستاگرام'; container.appendChild(igLink);
                }
                const list = document.createElement('ul');
                messengerPlatforms.forEach(platform => {
                    const item = messengerData.results[platform.key] || { ok: false, message: 'نتیجه‌ای دریافت نشد.' };
                    const li = document.createElement('li');
                    li.textContent = platform.label + ': ' + (item.ok ? '✓ ارسال شد' : '✕ ' + (item.message || 'ارسال ناموفق'));
                    list.appendChild(li);
                });
                container.appendChild(list);
            }
            if (finalResult) {
                finalResult.hidden = false;
                finalResult.className = 'wp-publish-final-result ' + (overallSuccess ? 'is-success' : 'is-error');
                appendPublicationSummary(finalResult);
            }
            result.hidden = false;
            result.className = 'wp-publishing-result ' + (overallSuccess ? 'is-success' : 'is-error');
            appendPublicationSummary(result);
            setTopbarStatus(overallSuccess ? 'انتشار همه کانال‌ها موفق' : 'انتشار ناقص؛ بررسی نتیجه‌ها', overallSuccess ? 'success' : 'error');
        } catch (error) {
            const message = error.message || 'خطا هنگام انتشار.';
            if (activeStep >= 0) updateStep(activeStep, 'error', 'ناموفق');
            setTopbarStatus('انتشار ناموفق', 'error');
            setProgress(activeStep >= 0 ? (activeStep / stepLabels.length) * 100 : 0, 'خطا در عملیات');
            if (modalSubtitle) modalSubtitle.textContent = 'عملیات در یکی از مراحل متوقف شد؛ وضعیت مراحل بالا را بررسی کنید.';
            if (finalResult) {
                finalResult.hidden = false;
                finalResult.className = 'wp-publish-final-result is-error';
                finalResult.replaceChildren();
                const heading = document.createElement('strong');
                heading.textContent = (articlePublished ? 'مقاله وردپرس منتشر شده؛ ' : '') + (instagramPublished ? 'پست اینستاگرام هم ارسال شده؛ ' : '') + message;
                finalResult.appendChild(heading);
                if (articlePublished && article && article.url) {
                    const link = document.createElement('a'); link.href = article.url; link.target = '_blank'; link.rel = 'noopener noreferrer'; link.textContent = 'مشاهده مقاله منتشرشده'; finalResult.appendChild(link);
                }
            }
            result.hidden = false;
            result.className = 'wp-publishing-result is-error';
            result.textContent = (articlePublished ? 'مقاله وردپرس منتشر شده است؛ ' : '') + message;
        } finally {
            finished = true;
            button.disabled = false;
            button.textContent = 'انتشار آزمایشی همه کانال‌ها';
            if (modalClose) modalClose.disabled = false;
            if (modalDone) modalDone.hidden = false;
            if (modalSubtitle && !instagramPublished) modalSubtitle.textContent = 'عملیات پایان یافت؛ نتیجهٔ هر مرحله مشخص شده است.';
        }
    });
    // Six-step setup wizard; all existing profile values continue using the current autosave endpoint.
    let wizardStep = 1;
    const wizardStorageKey = 'wp-publishing-active-step';
    const wizardDataReady = { settings: false, products: false, company: false };
    function initializeWizardStep() {
        if (wizardInitialized || !Object.values(wizardDataReady).every(Boolean)) return;
        wizardInitialized = true;
        let savedStep = 0;
        try { savedStep = Number(sessionStorage.getItem(wizardStorageKey)) || 0; } catch (_) {}
        const firstIncomplete = Array.from({length: 7}, (_, index) => index + 1).find(step => !wizardStepComplete(step));
        const defaultStep = firstIncomplete || 7;
        const savedStepAllowed = savedStep >= 1 && savedStep <= 7
            && Array.from({length: savedStep - 1}, (_, index) => wizardStepComplete(index + 1)).every(Boolean);
        wizardStep = savedStepAllowed ? savedStep : defaultStep;
        updateWizard();
        updateSetupProgress();
        document.querySelectorAll('.wp-initial-state-pending').forEach(node => node.classList.remove('wp-initial-state-pending'));
    }
    function wizardFieldComplete(name) {
        const field = form.elements.namedItem(name);
        if (!field) return false;
        if (name === 'language') return Boolean(field.value) && (field.value !== 'other' || Boolean(String(form.elements.namedItem('language_custom')?.value || '').trim()));
        return Boolean(String(field.value || '').trim());
    }
    const mediaUsage = [
        { toggle: 'wp-use-product-images-toggle', value: 'wp-use-product-images-value', content: 'wp-product-images-content' },
        { toggle: 'wp-use-company-images-toggle', value: 'wp-use-company-images-value', content: 'wp-company-images-content' },
        { toggle: 'wp-use-brand-logo-toggle', value: 'wp-use-brand-logo-value', content: 'wp-brand-logo-content' }
    ];
    function updateMediaUsage() {
        mediaUsage.forEach(item => {
            const toggle = document.getElementById(item.toggle);
            const value = document.getElementById(item.value);
            const content = document.getElementById(item.content);
            if (!toggle || !value) return;
            toggle.checked = value.value === '0';
            if (content) content.hidden = toggle.checked;
        });
    }
    mediaUsage.forEach(item => {
        const toggle = document.getElementById(item.toggle);
        const value = document.getElementById(item.value);
        if (!toggle || !value) return;
        toggle.addEventListener('change', () => {
            value.value = toggle.checked ? '0' : '1';
            updateMediaUsage();
            updateWizard();
            scheduleAutoSave(true);
        });
    });
    function mediaEnabled(name) {
        const field = document.getElementById(name);
        return !field || field.value !== '0';
    }
    function wizardStepComplete(step) {
        if (step === 1) return ['brand_name','site_topic','language','site_description','keywords'].every(wizardFieldComplete);
        if (step === 2) return ['target_audience','content_tone','content_depth','content_format','brand_voice','marketing_intensity','image_style'].every(wizardFieldComplete);
        if (step === 3) return Array.from(document.querySelectorAll('#wp-form-level-3 fieldset.wp-level3-question')).every(group => Boolean(group.querySelector('input[type="radio"]:checked')));
        if (step === 4) return !mediaEnabled('wp-use-product-images-value') || (Number(levelOneKnowledgeProgress.imageCount || 0) >= 25 && Number(levelOneKnowledgeProgress.namedCount || 0) === Number(levelOneKnowledgeProgress.imageCount || 0));
        if (step === 5) return !mediaEnabled('wp-use-company-images-value') || companyImageCount >= 10;
        if (step === 6) return true;
        if (step === 7) return !mediaEnabled('wp-use-brand-logo-value') || Boolean(logoPreview && logoPreview.closest('.wp-logo-add')?.classList.contains('has-logo'));
        return false;
    }
    function updateWizard() {
        // Do not apply temporary incomplete classes before the saved profile
        // and image counts have all been restored.
        if (!wizardInitialized) return;
        const guide = document.getElementById('wp-profile-warning');
        const guideTitle = document.getElementById('wp-step-guide-title');
        const guideDescription = document.getElementById('wp-step-guide-description');
        const guideIcon = guide?.querySelector('.wp-step-guide-icon');
        const guideCopy = [
            ['معرفی شرکت', 'نام برند، موضوع سایت، زبان، توضیحات و کلمات کلیدی را وارد کنید.'],
            ['اطلاعات پایه', 'مخاطبان، سبک نگارش، سطح و قالب محتوا و سایر تنظیمات برند را مشخص کنید.'],
            ['سؤالات تکمیلی', 'به پرسش‌های این بخش پاسخ دهید تا محتوای تولیدشده با ترجیحات شما هماهنگ باشد.'],
            ['تصاویر محصولات', 'حداقل ۲۵ تصویر محصول بارگذاری کنید و برای هر تصویر نام دقیق محصول را ثبت کنید.'],
            ['تصاویر شرکت یا کارخانه', 'حداقل ۱۰ تصویر همراه با تایتل از محیط، خط تولید، تیم، خدمات یا فضای شرکت اضافه کنید.'],
            ['اتصال شبکه‌های اجتماعی', 'در صورت نیاز، حساب‌ها و کانال‌های شبکه‌های اجتماعی خود را متصل و تنظیم کنید.'],
            ['لوگو و فعال‌سازی', 'لوگوی برند را بارگذاری کنید؛ سپس می‌توانید عملیات تولید و انتشار محتوا را فعال کنید.']
        ];
        const guideComplete = wizardStepComplete(wizardStep);
        if (guide && guideTitle && guideDescription) {
            guideTitle.textContent = guideCopy[wizardStep - 1][0];
            let description = guideCopy[wizardStep - 1][1];
            if (wizardStep === 4 && !mediaEnabled('wp-use-product-images-value')) description = 'استفاده از تصاویر محصولات غیرفعال است؛ این مرحله تکمیل‌شده محسوب می‌شود.';
            if (wizardStep === 5 && !mediaEnabled('wp-use-company-images-value')) description = 'استفاده از تصاویر شرکت غیرفعال است؛ این مرحله تکمیل‌شده محسوب می‌شود.';
            if (wizardStep === 7 && !mediaEnabled('wp-use-brand-logo-value')) description = 'استفاده از لوگوی برند غیرفعال است؛ این مرحله تکمیل‌شده محسوب می‌شود.';
            guideDescription.textContent = description;
            guide.classList.toggle('is-complete', guideComplete);
            guide.classList.toggle('is-warning', !guideComplete);
            if (guideIcon) guideIcon.textContent = guideComplete ? '✓' : '!';
        }
        const tabs = Array.from(document.querySelectorAll('[data-wizard-tab]'));
        const panels = Array.from(document.querySelectorAll('[data-wizard-panel]'));
        tabs.forEach(tab => {
            const n = Number(tab.dataset.wizardTab);
            tab.classList.toggle('is-active', n === wizardStep);
            tab.classList.toggle('is-complete', n < wizardStep && wizardStepComplete(n));
            tab.setAttribute('aria-selected', String(n === wizardStep));
            tab.disabled = n > 1 && !Array.from({length:n-1},(_,i)=>wizardStepComplete(i+1)).every(Boolean);
        });
        panels.forEach(panel => { panel.hidden = Number(panel.dataset.wizardPanel) !== wizardStep; });
        document.querySelectorAll('[data-wizard-actions]').forEach(actions => { actions.hidden = Number(actions.dataset.wizardActions) !== wizardStep; });
        document.querySelectorAll('[data-wizard-next]').forEach(button => { button.disabled = !wizardStepComplete(Number(button.dataset.wizardNext)); });
        const productCount = document.getElementById('wp-product-step-count');
        if (productCount) productCount.textContent = mediaEnabled('wp-use-product-images-value') ? Number(levelOneKnowledgeProgress.imageCount || 0).toLocaleString('fa-IR') + ' از ۲۵ تصویر · ' + Number(levelOneKnowledgeProgress.namedCount || 0).toLocaleString('fa-IR') + ' نام‌گذاری‌شده' : 'استفاده غیرفعال است';
        const companyCount = document.getElementById('wp-company-step-count');
        if (companyCount) companyCount.textContent = mediaEnabled('wp-use-company-images-value') ? companyImageCount.toLocaleString('fa-IR') + ' از ۱۰ تصویر' : 'استفاده غیرفعال است';
        const activate = document.getElementById('activate-content-operation');
        const logoHint = document.getElementById('wp-logo-activation-hint');
        if (activate) { activate.dataset.logoReady = wizardStepComplete(7) ? '1' : '0'; activate.disabled = !wizardStepComplete(7) && !activate.classList.contains('is-active'); }
        if (logoHint) logoHint.textContent = !mediaEnabled('wp-use-brand-logo-value') ? 'استفاده از لوگو غیرفعال است.' : (wizardStepComplete(7) ? 'لوگو ثبت شده است؛ امکان فعال‌سازی عملیات فراهم است.' : 'برای فعال‌سازی، لوگوی برند را بارگذاری کنید.');
    }
    function goWizard(step) {
        if (step < 1 || step > 7) return;
        for (let i=1;i<step;i++) if (!wizardStepComplete(i)) return;
        wizardStep = step;
        try { sessionStorage.setItem(wizardStorageKey, String(step)); } catch (_) {}
        updateWizard();
    }
    document.querySelectorAll('[data-wizard-tab]').forEach(tab => tab.addEventListener('click',()=>goWizard(Number(tab.dataset.wizardTab))));
    document.querySelectorAll('[data-wizard-next]').forEach(button => button.addEventListener('click',()=>goWizard(Number(button.dataset.wizardNext)+1)));
    document.querySelectorAll('[data-wizard-prev]').forEach(button => button.addEventListener('click',()=>goWizard(Number(button.dataset.wizardPrev)-1)));
    form.addEventListener('input',updateWizard);
    form.addEventListener('change',updateWizard);
    document.addEventListener('wp-level-one-knowledge-progress',event=>{levelOneKnowledgeProgress=event.detail||levelOneKnowledgeProgress;updateWizard();});
    document.addEventListener('wp-company-image-progress',event=>{companyImageCount=Math.max(0,Number(event.detail?.imageCount)||0);updateWizard();});
    if (logoInput) logoInput.addEventListener('change',updateWizard);
    fetch('modules/knowledge_base/images.php?collection=products',{credentials:'same-origin',cache:'no-store'}).then(r=>r.json()).then(d=>{if(d.success){const images=d.images||[];levelOneKnowledgeProgress={imageCount:images.length,namedCount:images.filter(x=>String(x.title||'').trim()).length};updateWizard();}}).catch(()=>{}).finally(()=>{wizardDataReady.products=true;initializeWizardStep();});
    fetch('modules/knowledge_base/images.php?collection=company',{credentials:'same-origin',cache:'no-store'}).then(r=>r.json()).then(d=>{if(d.success){companyImageCount=(d.images||[]).length;updateWizard();}}).catch(()=>{}).finally(()=>{wizardDataReady.company=true;initializeWizardStep();});
    const activationButton = document.getElementById('activate-content-operation');
    const activationToken = form.querySelector('input[name="csrf_token"]')?.value || '';
    const operationsEndpoint = new URL('../user-management/operation_toggle.php', new URL(form.dataset.settingsEndpoint, window.location.href)).href;
    function setOperationActive(active) {
        if (!activationButton) return;
        activationButton.classList.toggle('is-active', Boolean(active));
        activationButton.classList.toggle('is-inactive', !active);
        activationButton.setAttribute('aria-pressed', active ? 'true' : 'false');
        activationButton.textContent = active ? 'غیرفعال‌سازی عملیات' : 'فعال‌سازی عملیات';
        activationButton.disabled = !active && !wizardStepComplete(7);
    }
    async function operationRequest(action) {
        const body = new FormData();
        body.append('csrf_token', activationToken);
        body.append('action', action);
        const response = await fetch(operationsEndpoint, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
        const data = await readJsonResponse(response, 'تغییر وضعیت عملیات');
        if (!response.ok || !data.success) throw new Error(data.message || 'درخواست فعال‌سازی عملیات ناموفق بود.');
        return data;
    }
    if (activationButton) {
        operationRequest('status').then(data => setOperationActive(Boolean(data.active))).catch(error => {
            console.error('[Content operation status]', error);
        });
        activationButton.addEventListener('click', async () => {
            if (activationButton.disabled) return;
            const wasActive = activationButton.classList.contains('is-active');
            activationButton.disabled = true;
            activationButton.textContent = wasActive ? 'در حال غیرفعال‌سازی…' : 'در حال بررسی و فعال‌سازی…';
            try {
                const data = await operationRequest(wasActive ? 'deactivate' : 'activate');
                setOperationActive(Boolean(data.active));
                const alertBox = document.getElementById('wp-operation-alert');
                const alertMessage = document.getElementById('wp-operation-alert-message');
                if (alertBox && alertMessage) {
                    alertMessage.textContent = data.message || 'وضعیت عملیات به‌روزرسانی شد.';
                    alertBox.hidden = false;
                } else {
                    window.alert(data.message || 'وضعیت عملیات به‌روزرسانی شد.');
                }
            } catch (error) {
                setOperationActive(wasActive);
                const alertBox = document.getElementById('wp-operation-alert');
                const alertMessage = document.getElementById('wp-operation-alert-message');
                if (alertBox && alertMessage) {
                    alertMessage.textContent = error.message || 'فعال‌سازی عملیات ناموفق بود.';
                    alertBox.hidden = false;
                } else {
                    window.alert(error.message || 'فعال‌سازی عملیات ناموفق بود.');
                }
            } finally {
                if (activationButton.classList.contains('is-active')) activationButton.disabled = false;
                else activationButton.disabled = !wizardStepComplete(7);
            }
        });
    }
    updateWizard();

    
});
