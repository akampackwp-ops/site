<?php
declare(strict_types=1);
?>
<section class="panel wp-publishing-panel">
  
    <form id="wp-publishing-form" data-endpoint="modules/wordpress_publishing/publish.php" data-settings-endpoint="modules/wordpress_publishing/settings.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" id="wp-use-product-images-value" name="use_product_images" value="1">
        <input type="hidden" id="wp-use-company-images-value" name="use_company_images" value="1">
        <input type="hidden" id="wp-use-brand-logo-value" name="use_brand_logo" value="1">
        <h2>تنظیمات تولید و انتشار مقاله</h2>
       <nav class="wp-wizard-tabs" aria-label="مراحل تکمیل اطلاعات" role="tablist">
<button type="button" class="wp-wizard-tab is-active" data-wizard-tab="1" aria-selected="true"><span>۱</span>معرفی شرکت</button>
<button type="button" class="wp-wizard-tab" data-wizard-tab="2" aria-selected="false"><span>۲</span>اطلاعات پایه</button>
<button type="button" class="wp-wizard-tab" data-wizard-tab="3" aria-selected="false"><span>۳</span>سؤالات تکمیلی</button>
<button type="button" class="wp-wizard-tab" data-wizard-tab="4" aria-selected="false"><span>۴</span>تصاویر محصولات</button>
<button type="button" class="wp-wizard-tab" data-wizard-tab="5" aria-selected="false"><span>۵</span>تصاویر شرکت</button>
<button type="button" class="wp-wizard-tab" data-wizard-tab="6" aria-selected="false"><span>۶</span>اتصالات</button>
<button type="button" class="wp-wizard-tab" data-wizard-tab="7" aria-selected="false"><span>۷</span>لوگو و فعال‌سازی</button>
</nav>
        <div class="wp-setup-progress-row wp-initial-state-pending"><span class="wp-setup-progress-percent" id="wp-setup-progress-percent">۰٪</span><div class="wp-setup-progress-line" aria-label="میزان تکمیل اطلاعات"><div class="wp-setup-progress-fill" id="wp-setup-progress-fill"></div></div></div>
        <div id="wp-profile-warning" class="notice wp-profile-warning is-warning wp-initial-state-pending" role="status" aria-live="polite"><span class="wp-step-guide-icon" aria-hidden="true">!</span><div class="wp-step-guide-content"><strong id="wp-step-guide-title">معرفی شرکت</strong><p id="wp-step-guide-description">اطلاعات اصلی کسب‌وکار و سایت را کامل کنید.</p></div></div>
        <div id="wp-form-level-1" class="wp-form-level-panel wp-wizard-panel" data-wizard-panel="1" role="tabpanel">
            <div class="wp-profile-top-grid">
              <div class="wp-site-topic-box">
                <div class="wp-site-topic-fields">
                  <div>
                    <label for="wp-brand-name">نام سایت یا برند</label>
                    <input id="wp-brand-name" name="brand_name" type="text" maxlength="180" placeholder="نام سایت یا برند">
                  </div>
                  <div>
                    <label for="wp-site-topic">موضوع سایت</label>
                    <input id="wp-site-topic" name="site_topic" type="text" maxlength="180" required placeholder="مثلاً فروشگاه تجهیزات الکترونیک">
                  </div>
                </div>
              </div>
              <div class="wp-profile-options">
                <div class="wp-language-picker wp-profile-option-card">
                  <label for="wp-language">زبان تولید محتوا</label>
                  <div class="wp-language-control"><select id="wp-language" name="language" required>
                    <option value="fa">فارسی</option><option value="en">English</option><option value="ar">العربية</option><option value="tr">Türkçe</option><option value="de">Deutsch</option><option value="fr">Français</option><option value="es">Español</option><option value="it">Italiano</option><option value="other">زبان دیگر</option>
                  </select></div>
                  <input id="wp-language-custom" name="language_custom" type="text" maxlength="80" placeholder="نام زبان؛ مثلاً Korean" hidden>
                </div>
              </div>
            </div>
            <label for="wp-site-description">توضیح در مورد سایت</label>
            <textarea id="wp-site-description" name="site_description" rows="4" maxlength="2500" required placeholder="حوزه فعالیت، محصولات یا خدمات، مخاطبان و محدوده فعالیت سایت را توضیح دهید."></textarea>
            <label for="wp-seo-keywords">کلمات کلیدی</label>
            <div class="wp-keywords-field"><div class="wp-external-sites-box" id="wp-keywords-box"><div class="wp-external-sites-tags" id="wp-keywords-tags"></div><input type="text" id="wp-keywords-input" placeholder="" autocomplete="off"></div><input type="hidden" id="wp-seo-keywords" name="keywords" maxlength="1000" required></div>
        </div>
        <script>
(function(){
 const hidden=document.getElementById('wp-seo-keywords'),input=document.getElementById('wp-keywords-input'),tags=document.getElementById('wp-keywords-tags');
 if(!hidden||!input||!tags)return;
 let values=[];
 function render(){hidden.value=values.join(', ');tags.replaceChildren();values.forEach((value,i)=>{const tag=document.createElement('span');tag.className='wp-external-site-tag';const label=document.createElement('span');label.textContent=value;const remove=document.createElement('button');remove.type='button';remove.className='wp-external-site-remove';remove.textContent='×';remove.setAttribute('aria-label','حذف '+value);remove.addEventListener('click',()=>{values.splice(i,1);render();hidden.dispatchEvent(new Event('input',{bubbles:true}));});tag.append(label,remove);tags.appendChild(tag);});}
 function add(raw){String(raw||'').split(/[\n\r,،;؛]+/).map(x=>x.trim()).filter(Boolean).forEach(x=>{if(!values.some(v=>v.toLocaleLowerCase()===x.toLocaleLowerCase()))values.push(x);});render();hidden.dispatchEvent(new Event('input',{bubbles:true}));}
 input.addEventListener('keydown',e=>{if(['Enter',',','،',';','؛'].includes(e.key)){e.preventDefault();add(input.value);input.value='';}});
 input.addEventListener('paste',e=>{const t=e.clipboardData?.getData('text')||'';if(/[,،;؛\n\r]/.test(t)){e.preventDefault();add(t);input.value='';}});
 input.addEventListener('blur',()=>{if(input.value.trim()){add(input.value);input.value='';}});
 hidden.addEventListener('change',()=>{if(hidden.value&&!values.length){try{const parsed=JSON.parse(hidden.value);add(Array.isArray(parsed)?parsed.join(', '):hidden.value);}catch(_){add(hidden.value);}}});
 const observer=new MutationObserver(()=>{if(hidden.value&&!values.length)add(hidden.value);});observer.observe(hidden,{attributes:true,attributeFilter:['value']});
})();
</script>
        <div class="wp-wizard-actions" data-wizard-actions="1"><span class="wp-wizard-step-hint"></span><button type="button" class="wp-wizard-next" data-wizard-next="1">مرحله بعدی <span>←</span></button></div>
        <div id="wp-form-level-2" class="wp-form-level-panel wp-wizard-panel" data-wizard-panel="2" role="tabpanel" hidden>
  
            <label for="wp-target-audience">مخاطب اصلی شما چه کسانی هستند؟</label>
            <textarea id="wp-target-audience" name="target_audience" rows="2" maxlength="700" placeholder="مثلاً مدیران خرید، متخصصان فنی، صاحبان کسب‌وکار یا مصرف‌کنندگان خانگی"></textarea>
            <div class="wp-external-sites-field">
                <label for="wp-external-site-input">وب‌سایت‌های پیشنهادی برای لینک‌دهی خارجی</label>
                <div class="wp-external-sites-box" id="wp-external-sites-box">
                    <div class="wp-external-sites-tags" id="wp-external-sites-tags"></div>
                    <input type="text" id="wp-external-site-input" inputmode="url" placeholder="" autocomplete="off">
                </div>
                <input type="hidden" id="wp-external-link-sites" name="external_link_sites" value="[]">
                
            </div>
            <div class="wp-level2-choice-grid">
<div class="wp-level2-choice"><label for="wp-content-tone">سبک نگارش</label><select id="wp-content-tone" name="content_tone"><option value="">انتخاب کنید</option><option value="رسمی و تخصصی">رسمی و تخصصی</option><option value="صمیمی و دوستانه">صمیمی و دوستانه</option><option value="لوکس و باکلاس">لوکس و باکلاس</option><option value="ساده و روان">ساده و روان</option><option value="تبلیغاتی و بازاریابی">تبلیغاتی و بازاریابی</option></select></div>
<div class="wp-level2-choice"><label for="wp-content-depth">سطح مطالب</label><select id="wp-content-depth" name="content_depth"><option value="">انتخاب کنید</option><option value="عمومی و قابل فهم">عمومی و قابل فهم</option><option value="نیمه‌تخصصی">نیمه‌تخصصی</option><option value="تخصصی">تخصصی</option><option value="بسیار تخصصی">بسیار تخصصی</option></select></div>
<div class="wp-level2-choice"><label for="wp-content-format">نوع ارائه مطلب</label><select id="wp-content-format" name="content_format"><option value="">انتخاب کنید</option><option value="آموزش گام‌به‌گام">آموزش گام‌به‌گام</option><option value="روایت داستانی و جذاب">روایت داستانی و جذاب</option><option value="بررسی و مقایسه">بررسی و مقایسه</option><option value="پرسش و پاسخ">پرسش و پاسخ</option><option value="کاربردی و عملی">کاربردی و عملی</option></select></div>
<div class="wp-level2-choice"><label for="wp-brand-voice">زاویه دید</label><select id="wp-brand-voice" name="brand_voice"><option value="">انتخاب کنید</option><option value="از زبان خود برند">از زبان خود برند</option><option value="از زبان نویسنده">از زبان نویسنده</option><option value="بی‌طرف و سوم شخص">بی‌طرف و سوم شخص</option><option value="متناسب با نوع مقاله">متناسب با نوع مقاله</option></select></div>
<div class="wp-level2-choice"><label for="wp-marketing-intensity">میزان تبلیغاتی بودن</label><select id="wp-marketing-intensity" name="marketing_intensity"><option value="">انتخاب کنید</option><option value="نیمه تبلیغاتی">نیمه تبلیغاتی</option><option value="کاملاً تبلیغاتی">کاملاً تبلیغاتی</option><option value="بدون تبلیغات">بدون تبلیغات</option></select></div>
<div class="wp-level2-choice"><label for="wp-image-style">سبک تصاویر برند</label><select id="wp-image-style" name="image_style"><option value="">انتخاب کنید</option><option value="کاملاً واقعی و رئال">کاملاً واقعی و رئال</option><option value="هنری و خلاقانه">هنری و خلاقانه</option><option value="سه‌بعدی و رندرینگ">سه‌بعدی و رندرینگ</option><option value="صنعتی و حرفه‌ای">صنعتی و حرفه‌ای</option><option value="سینمایی و دراماتیک">سینمایی و دراماتیک</option></select></div>
</div></div>
<div class="wp-wizard-actions" data-wizard-actions="2"><button type="button" class="wp-wizard-prev" data-wizard-prev="2"><span>→</span> مرحله قبل</button><button type="button" class="wp-wizard-next" data-wizard-next="2">مرحله بعدی <span>←</span></button></div>
<div id="wp-form-level-3" class="wp-form-level-panel wp-wizard-panel" data-wizard-panel="3" role="tabpanel" hidden>
            

            <div class="wp-level2-choice-grid wp-level3-rules-grid">
                <div class="wp-level3-section"><div class="wp-level2-choice-grid">
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>اطلاعات نامطمئن چگونه بیان شود؟</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="اطلاعات نامطمئن چگونه بیان شود؟"><label class="wp-level3-radio-option"><input type="radio" name="fact_uncertainty" value="فقط اطلاعات قطعی بیان شود" aria-label="فقط اطلاعات قطعی بیان شود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">فقط اطلاعات قطعی بیان شود</span></label><label class="wp-level3-radio-option"><input type="radio" name="fact_uncertainty" value="با ذکر احتمال و عدم قطعیت بیان شود" aria-label="با ذکر احتمال و عدم قطعیت بیان شود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">با ذکر احتمال و عدم قطعیت بیان شود</span></label><label class="wp-level3-radio-option"><input type="radio" name="fact_uncertainty" value="در صورت نبود منبع معتبر، بیان نشود" aria-label="در صورت نبود منبع معتبر، بیان نشود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">در صورت نبود منبع معتبر، بیان نشود</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>استفاده از آمار و ارقام</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="استفاده از آمار و ارقام"><label class="wp-level3-radio-option"><input type="radio" name="statistics_sources" value="فقط با منبع معتبر بیان شود" aria-label="فقط با منبع معتبر بیان شود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">فقط با منبع معتبر بیان شود</span></label><label class="wp-level3-radio-option"><input type="radio" name="statistics_sources" value="مهم نیست؛ می‌تواند بیان شود" aria-label="مهم نیست؛ می‌تواند بیان شود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">مهم نیست؛ می‌تواند بیان شود</span></label><label class="wp-level3-radio-option"><input type="radio" name="statistics_sources" value="از آمار و ارقام استفاده نشود" aria-label="از آمار و ارقام استفاده نشود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">از آمار و ارقام استفاده نشود</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>بخش پرسش‌های متداول</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="بخش پرسش‌های متداول"><label class="wp-level3-radio-option"><input type="radio" name="faq_section" value="همیشه در انتهای مقاله باشد" aria-label="همیشه در انتهای مقاله باشد"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">همیشه در انتهای مقاله باشد</span></label><label class="wp-level3-radio-option"><input type="radio" name="faq_section" value="در صورت وجود سؤال واقعی و مفید" aria-label="در صورت وجود سؤال واقعی و مفید"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">در صورت وجود سؤال واقعی و مفید</span></label><label class="wp-level3-radio-option"><input type="radio" name="faq_section" value="اصلاً استفاده نشود" aria-label="اصلاً استفاده نشود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">اصلاً استفاده نشود</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>استفاده از واژه‌های انگلیسی در متن فارسی</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="استفاده از واژه‌های انگلیسی در متن فارسی"><label class="wp-level3-radio-option"><input type="radio" name="language_mixing" value="تا حد امکان معادل فارسی باشد" aria-label="تا حد امکان معادل فارسی باشد"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">تا حد امکان معادل فارسی باشد</span></label><label class="wp-level3-radio-option"><input type="radio" name="language_mixing" value="بدون محدودیت می‌توانی استفاده کنی" aria-label="بدون محدودیت می‌توانی استفاده کنی"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">بدون محدودیت می‌توانی استفاده کنی</span></label><label class="wp-level3-radio-option"><input type="radio" name="language_mixing" value="اصلاً از واژه انگلیسی استفاده نکن" aria-label="اصلاً از واژه انگلیسی استفاده نکن"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">اصلاً از واژه انگلیسی استفاده نکن</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>استفاده از ایموجی در محتوا</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="استفاده از ایموجی در محتوا"><label class="wp-level3-radio-option"><input type="radio" name="emoji_usage" value="محدود و فقط در موارد لازم" aria-label="محدود و فقط در موارد لازم"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">محدود و فقط در موارد لازم</span></label><label class="wp-level3-radio-option"><input type="radio" name="emoji_usage" value="بدون محدودیت راحت استفاده کن" aria-label="بدون محدودیت راحت استفاده کن"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">بدون محدودیت راحت استفاده کن</span></label><label class="wp-level3-radio-option"><input type="radio" name="emoji_usage" value="اصلاً استفاده نشود" aria-label="اصلاً استفاده نشود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">اصلاً استفاده نشود</span></label></div></fieldset>
                </div></div>
                <div class="wp-level3-section"><div class="wp-level2-choice-grid">
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>مقایسه با محصولات و برندهای رقیب</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="مقایسه با محصولات و برندهای رقیب"><label class="wp-level3-radio-option"><input type="radio" name="competitor_compare" value="بدون نام رقیب مقایسه کن" aria-label="بدون نام رقیب مقایسه کن"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">بدون نام رقیب مقایسه کن</span></label><label class="wp-level3-radio-option"><input type="radio" name="competitor_compare" value="راحت می‌توانی مقایسه کنی" aria-label="راحت می‌توانی مقایسه کنی"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">راحت می‌توانی مقایسه کنی</span></label><label class="wp-level3-radio-option"><input type="radio" name="competitor_compare" value="مقایسه به هر شکل ممنوع" aria-label="مقایسه به هر شکل ممنوع"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">مقایسه به هر شکل ممنوع</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>دعوت مستقیم به خرید یا ثبت سفارش</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="دعوت مستقیم به خرید یا ثبت سفارش"><label class="wp-level3-radio-option"><input type="radio" name="sales_cta" value="مجاز و ترجیحاً در پایان محتوا" aria-label="مجاز و ترجیحاً در پایان محتوا"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">مجاز و ترجیحاً در پایان محتوا</span></label><label class="wp-level3-radio-option"><input type="radio" name="sales_cta" value="فقط در محتوای تبلیغاتی" aria-label="فقط در محتوای تبلیغاتی"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">فقط در محتوای تبلیغاتی</span></label><label class="wp-level3-radio-option"><input type="radio" name="sales_cta" value="دعوت انجام نشود" aria-label="دعوت انجام نشود"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">دعوت انجام نشود</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>ذکر نام برندهای دیگر</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="ذکر نام برندهای دیگر"><label class="wp-level3-radio-option"><input type="radio" name="other_brands" value="مجاز در صورت ارتباط با موضوع" aria-label="مجاز در صورت ارتباط با موضوع"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">مجاز در صورت ارتباط با موضوع</span></label><label class="wp-level3-radio-option"><input type="radio" name="other_brands" value="محدودیتی نداری؛ استفاده کن" aria-label="محدودیتی نداری؛ استفاده کن"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">محدودیتی نداری؛ استفاده کن</span></label><label class="wp-level3-radio-option"><input type="radio" name="other_brands" value="از هیچ برندی اسم نیاور" aria-label="از هیچ برندی اسم نیاور"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">از هیچ برندی اسم نیاور</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>موضوعات خارج از حوزه فعالیت سایت</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="موضوعات خارج از حوزه فعالیت سایت"><label class="wp-level3-radio-option"><input type="radio" name="offtopic_content" value="فقط موضوعات مرتبط و مکمل" aria-label="فقط موضوعات مرتبط و مکمل"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">فقط موضوعات مرتبط و مکمل</span></label><label class="wp-level3-radio-option"><input type="radio" name="offtopic_content" value="کاملاً ممنوع است و استفاده نکن" aria-label="کاملاً ممنوع است و استفاده نکن"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">کاملاً ممنوع است و استفاده نکن</span></label><label class="wp-level3-radio-option"><input type="radio" name="offtopic_content" value="هوش مصنوعی تصمیم بگیرد" aria-label="هوش مصنوعی تصمیم بگیرد"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">هوش مصنوعی تصمیم بگیرد</span></label></div></fieldset>
                </div></div>
                <div class="wp-level3-section"><div class="wp-level2-choice-grid">
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>تغییر شکل، رنگ یا جزئیات محصول واقعی در تصویر</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="تغییر شکل، رنگ یا جزئیات محصول واقعی در تصویر"><label class="wp-level3-radio-option"><input type="radio" name="product_visual_accuracy" value="تغییرات کاملاً مجاز است" aria-label="تغییرات کاملاً مجاز است"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">تغییرات کاملاً مجاز است</span></label><label class="wp-level3-radio-option"><input type="radio" name="product_visual_accuracy" value="برای زیبایی تغییر جزئی مجاز است" aria-label="برای زیبایی تغییر جزئی مجاز است"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">برای زیبایی تغییر جزئی مجاز است</span></label><label class="wp-level3-radio-option"><input type="radio" name="product_visual_accuracy" value="کاملاً ممنوع؛ تطابق دقیق با مرجع" aria-label="کاملاً ممنوع؛ تطابق دقیق با مرجع"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">کاملاً ممنوع؛ تطابق دقیق با مرجع</span></label></div></fieldset>
                    <fieldset class="wp-level2-choice wp-level3-question"><legend>حضور انسان در تصاویر</legend><div class="wp-level3-radio-options" role="radiogroup" aria-label="حضور انسان در تصاویر"><label class="wp-level3-radio-option"><input type="radio" name="people_in_images" value="مجاز در صورت تناسب با موضوع" aria-label="مجاز در صورت تناسب با موضوع"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">مجاز در صورت تناسب با موضوع</span></label><label class="wp-level3-radio-option"><input type="radio" name="people_in_images" value="ترجیحاً بدون حضور انسان" aria-label="ترجیحاً بدون حضور انسان"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">ترجیحاً بدون حضور انسان</span></label><label class="wp-level3-radio-option"><input type="radio" name="people_in_images" value="همیشه بدون حضور انسان" aria-label="همیشه بدون حضور انسان"><span class="wp-level3-radio-dot" aria-hidden="true"></span><span class="wp-level3-radio-text">همیشه بدون حضور انسان</span></label></div></fieldset>
                </div></div>
            </div>
            <div class="wp-level3-custom-rules">
                <label for="wp-content-preferences">دستورالعمل‌ها و ترجیحات اختصاصی دیگر</label>
                <textarea id="wp-content-preferences" name="content_preferences" rows="3" maxlength="2000" placeholder="هر قانون یا ترجیح دیگری که در سؤال‌های بالا وجود ندارد بنویسید..."></textarea>
                <label for="wp-content-avoid">عبارت‌ها، موضوعات یا مواردی که مطلقاً نباید استفاده شوند</label>
                <textarea id="wp-content-avoid" name="content_avoid" rows="3" maxlength="1500" placeholder="مثلاً نام برندهای خاص، ادعاهای مشخص، عبارت‌ها یا موضوعات ممنوع..."></textarea>
            </div>
        </div>

        <div class="wp-wizard-actions" data-wizard-actions="3"><button type="button" class="wp-wizard-prev" data-wizard-prev="3"><span>→</span> مرحله قبل</button><button type="button" class="wp-wizard-next" data-wizard-next="3">مرحله بعدی <span>←</span></button></div>
       
    </form>
    <section class="wp-wizard-panel wp-wizard-media-panel" id="wp-wizard-products" data-wizard-panel="4" hidden>
     
     
    <div class="wp-media-usage-control"><label class="wp-media-switch"><input type="checkbox" id="wp-use-product-images-toggle"><span class="wp-media-switch-track"></span></label><span>نمی‌خواهم از تصاویر محصولاتم استفاده شود</span></div>
    <div id="wp-product-images-content">
    <section class="wp-knowledge-section" id="wp-user-image-knowledge" aria-labelledby="wp-user-image-heading">
      
      <input type="file" id="wp-user-image-files" accept=".jpg,.jpeg,.png,.webp" multiple hidden>
      <div id="wp-user-image-dropzone" class="wp-knowledge-dropzone" role="button" tabindex="0" aria-controls="wp-user-image-files"><span class="wp-knowledge-upload-icon" aria-hidden="true">＋</span><strong>تصاویر را اینجا بکش یا برای انتخاب کلیک کن</strong><span>JPG، PNG و WebP · حداکثر ۲۵ مگابایت برای هر تصویر · تا ۲۰ تصویر در هر نوبت</span></div>
      <div id="wp-user-image-status" class="wp-knowledge-status" role="status" aria-live="polite" hidden></div>
      <div id="wp-user-image-count" class="wp-user-image-count"><span class="wp-user-image-count-icon" aria-hidden="true">▧</span><div><strong id="wp-user-image-count-number">۰</strong><span>تصویر ذخیره‌شده با <strong id="wp-user-image-title-count">۰</strong> تایتل</span></div></div>
      <div id="wp-user-image-list" class="wp-knowledge-list"><p class="wp-knowledge-empty">در حال دریافت تصاویر…</p></div>
    </section>
    </div>
    <script>
    (function () {
      const input=document.getElementById('wp-user-image-files'), zone=document.getElementById('wp-user-image-dropzone');
      const list=document.getElementById('wp-user-image-list'), status=document.getElementById('wp-user-image-status'), countNumber=document.getElementById('wp-user-image-count-number');
      const token=document.querySelector('#wp-publishing-form [name="csrf_token"]');
      const endpoint='modules/knowledge_base/images.php';
      if(!input||!zone||!list||!status||!token)return;
      function message(text,error){status.hidden=false;status.className='wp-knowledge-status'+(error?' is-error':' is-success');status.textContent=text;}
      let savedImagesCount=0;
      function updateLevelOneStatus(){
        const imageCards=Array.from(list.querySelectorAll('.wp-user-image-title'));
        const namedImages=imageCards.filter(field=>field.value.trim().length>0).length;
        const titleCount=document.getElementById('wp-user-image-title-count');
        if(titleCount)titleCount.textContent=new Intl.NumberFormat('fa-IR').format(namedImages);
        const form=document.getElementById('wp-publishing-form');
        const baseComplete=form&&['language','site_topic','site_description','keywords'].every(name=>{
          const field=form.elements.namedItem(name);
          return field&&String(field.value||'').trim()!==''&&(name!=='language'||field.value!=='other'||String(form.elements.namedItem('language_custom')?.value||'').trim()!=='');
        });
        const complete=Boolean(baseComplete&&savedImagesCount>=10&&namedImages===savedImagesCount);
        const levelOneTab=document.querySelector('[data-form-level="1"]');
        const levelTwoTab=document.querySelector('[data-form-level="2"]');
        if(levelOneTab)levelOneTab.classList.toggle('is-complete',complete);
        if(levelTwoTab)levelTwoTab.classList.toggle('is-complete',complete);
        document.dispatchEvent(new CustomEvent('wp-level-one-knowledge-progress',{detail:{imageCount:savedImagesCount,namedCount:namedImages,complete}}));
      }
      const publishingForm=document.getElementById('wp-publishing-form');
      if(publishingForm){
        publishingForm.addEventListener('input',updateLevelOneStatus);
        publishingForm.addEventListener('change',updateLevelOneStatus);
      }
      document.querySelectorAll('[data-form-level]').forEach(tab=>tab.addEventListener('click',()=>{
        const level=tab.dataset.formLevel;
        document.querySelectorAll('[data-form-level]').forEach(item=>{
          const active=item.dataset.formLevel===level;
          item.classList.toggle('is-active',active);
          item.setAttribute('aria-selected',String(active));
        });
        document.querySelectorAll('.wp-form-level-panel').forEach(panel=>{panel.hidden=panel.id!=='wp-form-level-'+level;});
      }));
      async function request(body){const r=await fetch(endpoint,{method:body?'POST':'GET',body:body||undefined,credentials:'same-origin',cache:'no-store'});const d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'عملیات ناموفق بود.');return d;}
      async function load(){
        try{
          const d=await request(null);list.replaceChildren();savedImagesCount=d.images.length;if(countNumber)countNumber.textContent=new Intl.NumberFormat('fa-IR').format(d.images.length);
          list.classList.add('wp-user-image-grid');
          if(!d.images.length){const p=document.createElement('p');p.className='wp-knowledge-empty';p.classList.add('wp-user-image-empty');p.textContent='هنوز تصویری به پایگاه دانش سایت اضافه نشده است.';list.appendChild(p);updateLevelOneStatus();return;}
          d.images.forEach(img=>{
            const card=document.createElement('div');card.className='wp-user-image-card';
            const frame=document.createElement('div');frame.className='wp-user-image-frame';
            const preview=document.createElement('img');preview.className='wp-user-image-preview';preview.src=img.data_url;preview.alt=img.title||'تصویر محصول';
            const iconButton=(label,svg)=>{const b=document.createElement('button');b.type='button';b.title=label;b.setAttribute('aria-label',label);b.className='wp-user-image-icon-button';b.innerHTML=svg;return b;};
            
            const del=iconButton('حذف تصویر','<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="m19 6-1 14H6L5 6"/><path d="M10 11v5M14 11v5"/></svg>');del.classList.add('wp-user-image-delete');
            const title=document.createElement('input');title.className='wp-user-image-title';title.value=img.title||'';title.maxLength=180;title.placeholder='نام و مشخصات محصول را وارد کنید';
            const saveTitle=async()=>{const b=new FormData();b.append('csrf_token',token.value);b.append('action','update');b.append('image_id',img.id);b.append('title',title.value);b.append('description',img.description||'');const result=await request(b);message(result.message,false);};
            title.addEventListener('input',updateLevelOneStatus);
            title.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();title.blur();}});
            title.addEventListener('blur',async()=>{if(title.value.trim()===(img.title||''))return;title.disabled=true;try{await saveTitle();img.title=title.value.trim();preview.alt=img.title||'تصویر محصول';updateLevelOneStatus();}catch(e){message(e.message,true);}finally{title.disabled=false;}});
            del.addEventListener('click',async()=>{if(!(await window.appConfirm('این تصویر از پایگاه دانش سایت حذف شود؟')))return;del.disabled=true;try{const b=new FormData();b.append('csrf_token',token.value);b.append('action','delete');b.append('image_id',img.id);const result=await request(b);message(result.message,false);await load();}catch(e){message(e.message,true);del.disabled=false;}});
            frame.append(preview,del);card.append(frame,title);list.appendChild(card);
          });
          updateLevelOneStatus();
        }catch(e){list.replaceChildren();const p=document.createElement('p');p.className='wp-knowledge-empty is-error';p.textContent=e.message;list.appendChild(p);}
      }
      async function upload(files){
        const chosen=Array.from(files||[]);if(!chosen.length)return;
        if(chosen.length>20){message('در هر نوبت حداکثر ۲۰ تصویر انتخاب کنید.',true);input.value='';return;}
        const b=new FormData();b.append('csrf_token',token.value);b.append('action','upload');chosen.forEach(f=>b.append('knowledge_images[]',f));
        zone.classList.add('is-uploading');message('در حال فشرده‌سازی و ذخیره تصاویر…',false);
        try{const d=await request(b);const results=d.results||[];const saved=results.filter(x=>x.success).length;const failed=results.length-saved;let summary=saved+' تصویر از '+chosen.length+' تصویر ذخیره شد؛ نام دقیق هر محصول را در کادر زیر تصویر وارد کنید.';if(failed)summary+='؛ '+failed+' تصویر ناموفق بود';message(summary,failed>0);await load();}
        catch(e){message(e.message,true);}finally{zone.classList.remove('is-uploading');input.value='';}
      }
      zone.addEventListener('click',()=>input.click());
      zone.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();input.click();}});
      input.addEventListener('change',()=>upload(input.files));
      ['dragenter','dragover'].forEach(t=>zone.addEventListener(t,e=>{e.preventDefault();zone.classList.add('is-dragging');}));
      ['dragleave','drop'].forEach(t=>zone.addEventListener(t,e=>{e.preventDefault();zone.classList.remove('is-dragging');}));
      zone.addEventListener('drop',e=>upload(e.dataTransfer?e.dataTransfer.files:[]));
      load();
    })();
    </script>
      <div class="wp-wizard-actions"><button type="button" class="wp-wizard-prev" data-wizard-prev="4"><span>→</span> مرحله قبل</button><button type="button" class="wp-wizard-next" data-wizard-next="4">مرحله بعدی <span>←</span></button></div>
    </section>
    <section class="wp-wizard-panel wp-wizard-media-panel" id="wp-wizard-company" data-wizard-panel="5" hidden>
      <div class="wp-media-usage-control"><label class="wp-media-switch"><input type="checkbox" id="wp-use-company-images-toggle"><span class="wp-media-switch-track"></span></label><span>نمی‌خواهم از تصاویر شرکت استفاده شود</span></div>
      <div id="wp-company-images-content">
      <input type="file" id="wp-company-image-files" accept=".jpg,.jpeg,.png,.webp" multiple hidden>
      <div id="wp-company-image-dropzone" class="wp-knowledge-dropzone" role="button" tabindex="0" aria-controls="wp-company-image-files"><span class="wp-knowledge-upload-icon" aria-hidden="true">＋</span><strong>تصاویر شرکت را اینجا بکشید یا برای انتخاب کلیک کنید</strong><span>JPG، PNG و WebP · حداکثر ۲۵ مگابایت برای هر تصویر · تا ۲۰ تصویر در هر نوبت</span></div>
      <div id="wp-company-image-status" class="wp-knowledge-status" role="status" aria-live="polite" hidden></div>
      <div class="wp-user-image-count"><span class="wp-user-image-count-icon" aria-hidden="true">▧</span><div>
      
  <strong id="wp-company-image-count-number">۰</strong><span>تصویر ذخیره‌شده با <strong id="wp-company-image-title-count">۰</strong> تایتل</span>
      
  
      
      </div></div>
      <div id="wp-company-image-list" class="wp-knowledge-list"><p class="wp-knowledge-empty">در حال دریافت تصاویر…</p></div>
      <script>
      (function(){
        const input=document.getElementById('wp-company-image-files'),zone=document.getElementById('wp-company-image-dropzone'),list=document.getElementById('wp-company-image-list'),status=document.getElementById('wp-company-image-status'),count=document.getElementById('wp-company-image-count-number');
        const token=document.querySelector('#wp-publishing-form [name="csrf_token"]'),endpoint='modules/knowledge_base/images.php?collection=company';
        if(!input||!zone||!list||!status||!token)return;
        let total=0;
        function message(v,error){status.hidden=false;status.className='wp-knowledge-status'+(error?' is-error':' is-success');status.textContent=v;}
        function progress(){const n=document.getElementById('wp-company-step-count');if(n)n.textContent=total.toLocaleString('fa-IR')+' از ۱۰ تصویر';document.dispatchEvent(new CustomEvent('wp-company-image-progress',{detail:{imageCount:total}}));}
        async function load(){try{const r=await fetch(endpoint,{credentials:'same-origin',cache:'no-store'}),d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'تصاویر شرکت بارگذاری نشد.');total=(d.images||[]).length;if(count)count.textContent=total.toLocaleString('fa-IR');const titleCount=document.getElementById('wp-company-image-title-count');if(titleCount)titleCount.textContent=(d.images||[]).filter(img=>String(img.title||'').trim()!=='').length.toLocaleString('fa-IR');list.replaceChildren();list.classList.add('wp-user-image-grid');if(!total){const p=document.createElement('p');p.className='wp-knowledge-empty';p.textContent='هنوز تصویری برای شرکت ثبت نشده است.';list.appendChild(p);}(d.images||[]).forEach(img=>{const card=document.createElement('div');card.className='wp-user-image-card';const frame=document.createElement('div');frame.className='wp-user-image-frame';const pic=document.createElement('img');pic.className='wp-user-image-preview';pic.src=img.data_url;pic.alt=img.title||'تصویر شرکت';frame.appendChild(pic);const meta=document.createElement('div');meta.className='wp-company-image-meta';const title=document.createElement('input');title.type='text';title.maxLength=180;title.placeholder='عنوان تصویر شرکت';title.value=img.title||'';title.className='wp-company-image-title';title.setAttribute('aria-label','عنوان تصویر شرکت');title.addEventListener('change',()=>{saveTitle(img.id,title.value);const titleCount=document.getElementById('wp-company-image-title-count');if(titleCount){const named=Array.from(list.querySelectorAll('.wp-company-image-title')).filter(field=>field.value.trim()!=='').length;titleCount.textContent=named.toLocaleString('fa-IR');}});meta.appendChild(title);const del=document.createElement('button');del.type='button';del.className='wp-user-image-icon-button wp-user-image-delete';del.title='حذف تصویر';del.setAttribute('aria-label','حذف تصویر');del.innerHTML='<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"></path><path d="M8 6V4h8v2"></path><path d="m19 6-1 14H6L5 6"></path><path d="M10 11v5M14 11v5"></path></svg>';del.addEventListener('click',()=>deleteImage(img.id));frame.appendChild(del);card.appendChild(frame);card.appendChild(meta);list.appendChild(card);});progress();}catch(e){list.textContent=e.message;}}
        async function saveTitle(id,title){const body=new FormData();body.append('csrf_token',token.value);body.append('action','update');body.append('image_id',id);body.append('title',title);try{const r=await fetch(endpoint,{method:'POST',body,credentials:'same-origin'}),d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'عنوان ذخیره نشد.');message('عنوان تصویر ذخیره شد.',false);}catch(e){message(e.message,true);}}
        async function deleteImage(id){if(!(await window.appConfirm('این تصویر شرکت حذف شود؟')))return;const body=new FormData();body.append('csrf_token',token.value);body.append('action','delete');body.append('image_id',id);try{const r=await fetch(endpoint,{method:'POST',body,credentials:'same-origin'}),d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'حذف تصویر ناموفق بود.');message('تصویر حذف شد.',false);await load();}catch(e){message(e.message,true);}}
        async function upload(files){const chosen=Array.from(files||[]);if(!chosen.length)return;if(chosen.length>20){message('در هر نوبت حداکثر ۲۰ تصویر انتخاب کنید.',true);input.value='';return;}const body=new FormData();body.append('csrf_token',token.value);body.append('action','upload');chosen.forEach(f=>body.append('knowledge_images[]',f));zone.classList.add('is-uploading');message('در حال ذخیره تصاویر شرکت…',false);try{const r=await fetch(endpoint,{method:'POST',body,credentials:'same-origin'}),d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'ذخیره تصاویر ناموفق بود.');const ok=(d.results||[]).filter(x=>x.success).length;message(ok+' تصویر از '+chosen.length+' تصویر ذخیره شد.',ok!==chosen.length);await load();}catch(e){message(e.message,true);}finally{zone.classList.remove('is-uploading');input.value='';}}
        zone.addEventListener('click',()=>input.click());zone.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();input.click();}});input.addEventListener('change',()=>upload(input.files));['dragenter','dragover'].forEach(t=>zone.addEventListener(t,e=>{e.preventDefault();zone.classList.add('is-dragging');}));['dragleave','drop'].forEach(t=>zone.addEventListener(t,e=>{e.preventDefault();zone.classList.remove('is-dragging');}));zone.addEventListener('drop',e=>upload(e.dataTransfer?e.dataTransfer.files:[]));load();
      })();
      </script>
      </div>
      <div class="wp-wizard-actions"><button type="button" class="wp-wizard-prev" data-wizard-prev="5"><span>→</span> مرحله قبل</button><button type="button" class="wp-wizard-next" data-wizard-next="5">مرحله بعدی <span>←</span></button></div>
    </section>
        <section class="wp-wizard-panel wp-wizard-media-panel wp-wizard-connections-panel" id="wp-wizard-connections" data-wizard-panel="6" hidden>
     
      <?php require APP_ROOT . '/modules/instagram_connect/index.php'; ?>
      <div class="wp-wizard-actions"><button type="button" class="wp-wizard-prev" data-wizard-prev="6"><span>→</span> مرحله قبل</button><button type="button" class="wp-wizard-next" data-wizard-next="6">مرحله بعدی <span>←</span></button></div>
    </section>
<section class="wp-wizard-panel wp-wizard-media-panel wp-wizard-logo-panel" id="wp-wizard-logo" data-wizard-panel="7" hidden>
      <div class="wp-media-usage-control"><label class="wp-media-switch"><input type="checkbox" id="wp-use-brand-logo-toggle"><span class="wp-media-switch-track"></span></label><span>نمی‌خواهم از لوگوی برند استفاده شود</span></div>
      <div id="wp-brand-logo-content">
      <div class="wp-brand-logo-upload wp-level-logo-upload"><label for="wp-brand-logo" class="wp-logo-add" title="افزودن یا جایگزینی لوگوی برند" aria-label="افزودن یا جایگزینی لوگوی برند"><span class="wp-logo-plus" aria-hidden="true">＋</span><span class="wp-logo-hint">بارگذاری لوگو</span><img id="wp-brand-logo-preview" class="wp-brand-logo-preview" alt="" hidden></label><button type="button" class="wp-logo-remove" aria-label="حذف لوگو" title="حذف لوگو">×</button><input id="wp-brand-logo" name="brand_logo" type="file" accept="image/png,image/jpeg,image/webp" form="wp-publishing-form" hidden></div>
      <div id="wp-logo-completion" class="wp-logo-completion" hidden><span class="wp-logo-completion-icon">✅</span><h1>اطلاعات کسب‌وکار با موفقیت تکمیل شد</h1><p>لوگوی برند ثبت شد و مراحل راه‌اندازی با موفقیت به پایان رسید.</p></div>
      </div>
       <div class="wp-wizard-activation"><button type="button" id="activate-content-operation" class="wp-operation-toggle is-inactive" aria-pressed="false" disabled>فعال‌سازی عملیات</button></div>
       <div class="prepared-message-preference">
         <label for="daily-prepared-messages">
           <input type="checkbox" id="daily-prepared-messages" disabled>
           <span>مایل هستم پیام‌های روزانه و مناسبتی مانند صبح‌بخیر و تبریک‌ها را در پیام‌رسان‌های متصل دریافت کنم.</span>
         </label>
         <p id="daily-prepared-messages-status" role="status">در حال دریافت وضعیت انتخاب شما…</p>
       </div>
       <script>
       document.addEventListener('DOMContentLoaded', function () {
         const choice = document.getElementById('daily-prepared-messages');
         const status = document.getElementById('daily-prepared-messages-status');
         if (!choice || !status) return;
         const endpoint = 'modules/prepared-messages/preference.php';
         const token = <?= json_encode(csrf_token()) ?>;
         fetch(endpoint, {credentials:'same-origin', cache:'no-store'})
           .then(response => response.json())
           .then(data => {
             if (!data.success) throw new Error(data.message || 'وضعیت دریافت نشد.');
             choice.checked = Boolean(data.enabled);
             choice.disabled = false;
             status.textContent = '';
           })
           .catch(error => { status.textContent = error.message || 'دریافت وضعیت ناموفق بود.'; });
         choice.addEventListener('change', async function () {
           const selected = choice.checked;
           choice.disabled = true;
           status.textContent = 'در حال ذخیره…';
           const body = new FormData();
           body.append('csrf_token', token);
           body.append('enabled', selected ? '1' : '0');
           try {
             const response = await fetch(endpoint, {method:'POST', body, credentials:'same-origin', cache:'no-store'});
             const data = await response.json();
             if (!response.ok || !data.success) throw new Error(data.message || 'ذخیره انتخاب انجام نشد.');
             status.textContent = data.message || 'ترجیح شما ذخیره شد.';
           } catch (error) {
             choice.checked = !selected;
             status.textContent = error.message || 'ذخیره انتخاب انجام نشد.';
           } finally {
             choice.disabled = false;
           }
         });
       });
       </script>
      <div class="wp-wizard-actions"><button type="button" class="wp-wizard-prev" data-wizard-prev="7"><span>→</span> مرحله قبل</button></div>
    </section>
    <div id="wp-publishing-result" class="wp-publishing-result" role="status" aria-live="polite" hidden></div>
    <div id="wp-publish-modal" class="wp-publish-modal" hidden aria-hidden="true">
      <div class="wp-publish-modal-backdrop" data-close-publish-modal></div>
      <section class="wp-publish-dialog" role="dialog" aria-modal="true" aria-labelledby="wp-publish-modal-title">
        <button type="button" class="wp-publish-close" id="wp-publish-close" aria-label="بستن پنجره" disabled>×</button>
        <div class="wp-publish-modal-mark" aria-hidden="true">↗</div>
        <h2 id="wp-publish-modal-title">در حال انتشار محتوا</h2>
        <p class="wp-publish-modal-subtitle" id="wp-publish-modal-subtitle">لطفاً تا پایان عملیات این پنجره را باز نگه دارید.</p>
        <div class="wp-publish-progress-row"><strong id="wp-publish-percent">۰٪</strong><span id="wp-publish-progress-label">آماده‌سازی</span></div>
        <div class="wp-publish-progress-track"><div id="wp-publish-progress-bar" class="wp-publish-progress-bar"></div></div>
        <ol id="wp-publish-steps" class="wp-publish-steps">
          <li data-publish-step="0"><span class="wp-publish-step-icon">1</span><span><strong>ذخیره تنظیمات</strong><small>ثبت اطلاعات سایت</small></span><em>در انتظار</em></li>
          <li data-publish-step="1"><span class="wp-publish-step-icon">2</span><span><strong>انتشار مقاله وردپرس</strong><small>ساخت و انتشار مقاله</small></span><em>در انتظار</em></li>
          <li data-publish-step="2"><span class="wp-publish-step-icon">3</span><span><strong>ساخت کپشن اینستاگرام</strong><small>افزودن لینک مقاله</small></span><em>در انتظار</em></li>
          <li data-publish-step="3"><span class="wp-publish-step-icon">4</span><span><strong>آماده‌سازی تصویر</strong><small>تولید تصویر پست</small></span><em>در انتظار</em></li>
          <li data-publish-step="4"><span class="wp-publish-step-icon">5</span><span><strong>انتشار اینستاگرام</strong><small>ارسال پست و اتصال لینک‌ها</small></span><em>در انتظار</em></li>
          <li data-publish-step="5"><span class="wp-publish-step-icon">6</span><span><strong>ارسال به تلگرام</strong><small>ارسال تصویر و لینک مقاله</small></span><em>در انتظار</em></li>
          <li data-publish-step="6"><span class="wp-publish-step-icon">7</span><span><strong>ارسال به ایتا</strong><small>ارسال تصویر و لینک مقاله</small></span><em>در انتظار</em></li>
          <li data-publish-step="7"><span class="wp-publish-step-icon">8</span><span><strong>ارسال به بله</strong><small>ارسال تصویر و لینک مقاله</small></span><em>در انتظار</em></li>
          <li data-publish-step="8"><span class="wp-publish-step-icon">9</span><span><strong>ارسال به روبیکا</strong><small>ارسال تصویر و لینک مقاله</small></span><em>در انتظار</em></li>
        </ol>
        <div id="wp-publish-final-result" class="wp-publish-final-result" hidden></div>
        <button type="button" id="wp-publish-done" class="wp-publish-done" hidden>بستن و مشاهده نتیجه</button>
      </section>
    </div>

<div id="wp-operation-alert" class="wp-operation-alert" hidden aria-hidden="true">
  <div class="wp-operation-alert-backdrop" data-close-operation-alert></div>
  <section class="wp-operation-alert-dialog" role="dialog" aria-modal="true" aria-labelledby="wp-operation-alert-title">
    <button type="button" class="wp-operation-alert-close" data-close-operation-alert aria-label="بستن">×</button>
    <div class="wp-operation-alert-icon" aria-hidden="true">!</div>
    <h3 id="wp-operation-alert-title">موارد لازم برای فعال‌سازی</h3>
    <div id="wp-operation-alert-message" role="alert"></div>
    <button type="button" class="wp-operation-alert-ok" data-close-operation-alert>متوجه شدم</button>
  </section>
</div>

</section><script src="modules/wordpress_publishing/assets/js/wordpress_publishing.js?v=24" defer></script>
