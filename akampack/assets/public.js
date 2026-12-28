(() => {
'use strict';

document.documentElement.classList.add('js');

document.addEventListener('click', event => {
  if (!(event.target instanceof Element)) return;
  document.querySelectorAll('details.hem2-language[open]').forEach(menu => {
    if (!menu.contains(event.target)) menu.open = false;
  });
  const option = event.target.closest('.hem2-language-option');
  if (!option || option instanceof HTMLAnchorElement) return;
  const destination = option.dataset.href;
  if (destination) window.location.assign(destination);
});

const toggle = document.querySelector('.public-menu-toggle');
const header = toggle?.closest('.public-header');
const navigation = document.getElementById('public-navigation');

if (toggle && header && navigation) {
  const close = (restoreFocus = false) => {
    header.classList.remove('menu-open');
    toggle.setAttribute('aria-expanded', 'false');
    if (restoreFocus) toggle.focus();
  };

  toggle.addEventListener('click', () => {
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    header.classList.toggle('menu-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    if (open) navigation.querySelector('a')?.focus();
  });

  navigation.addEventListener('click', event => {
    if (event.target instanceof Element && event.target.closest('a')) close();
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') close(true);
  });

  window.addEventListener('resize', () => {
    if (window.innerWidth > 760) close();
  });
}

const formMessages = {
  fa: {required:'تکمیل این فیلد الزامی است.', email:'لطفاً یک نشانی ایمیل معتبر وارد کنید.', phone:'لطفاً شماره همراه را بررسی کنید.', generic:'مقدار واردشده معتبر نیست.', sending:'در حال ارسال درخواست…', sent:'درخواست شما با موفقیت ارسال شد. کارشناسان آکام‌پک با شما تماس می‌گیرند.', failed:'ارسال درخواست انجام نشد. لطفاً دوباره تلاش کنید.'},
  en: {required:'Please fill out this field.', email:'Please enter a valid email address.', phone:'Please check the phone number.', generic:'Please enter a valid value.', sending:'Sending your request…', sent:'Your request has been sent successfully. Our team will contact you.', failed:'Your request could not be sent. Please try again.'},
  ar: {required:'يرجى ملء هذا الحقل.', email:'يرجى إدخال عنوان بريد إلكتروني صالح.', phone:'يرجى التحقق من رقم الهاتف.', generic:'يرجى إدخال قيمة صالحة.', sending:'جارٍ إرسال طلبك…', sent:'تم إرسال طلبك بنجاح. سيتواصل معك فريقنا.', failed:'تعذر إرسال طلبك. يرجى المحاولة مرة أخرى.'},
  fr: {required:'Veuillez remplir ce champ.', email:'Veuillez saisir une adresse e-mail valide.', phone:'Veuillez vérifier le numéro de téléphone.', generic:'Veuillez saisir une valeur valide.', sending:'Envoi de votre demande…', sent:'Votre demande a bien été envoyée. Notre équipe vous contactera.', failed:'Votre demande n’a pas pu être envoyée. Veuillez réessayer.'},
  ru: {required:'Заполните это поле.', email:'Введите действительный адрес электронной почты.', phone:'Проверьте номер телефона.', generic:'Введите допустимое значение.', sending:'Отправка запроса…', sent:'Ваш запрос успешно отправлен. Наши специалисты свяжутся с вами.', failed:'Не удалось отправить запрос. Попробуйте ещё раз.'},
  tr: {required:'Lütfen bu alanı doldurun.', email:'Lütfen geçerli bir e-posta adresi girin.', phone:'Lütfen telefon numarasını kontrol edin.', generic:'Lütfen geçerli bir değer girin.', sending:'Talebiniz gönderiliyor…', sent:'Talebiniz başarıyla gönderildi. Ekibimiz sizinle iletişime geçecek.', failed:'Talebiniz gönderilemedi. Lütfen tekrar deneyin.'},
  zh: {required:'请填写此字段。', email:'请输入有效的电子邮件地址。', phone:'请检查电话号码。', generic:'请输入有效内容。', sending:'正在发送请求…', sent:'请求已成功发送。我们的团队将与您联系。', failed:'请求发送失败，请重试。'}
};

const language = (document.documentElement.lang || 'fa').toLowerCase().split('-')[0];

 // English pages display Latin digits without changing stored content or form values.
if (language === 'en') {
  const latinizeDigits = value => value.replace(/[۰-۹٠-٩]/g, digit => {
    const code = digit.charCodeAt(0);
    return String(code >= 0x06F0 && code <= 0x06F9 ? code - 0x06F0 : code - 0x0660);
  });
  const ignoredTextParents = 'script,style,noscript,textarea,input,select,option';
  const normalizeText = root => {
    if (!root) return;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
      acceptNode(node) {
        if (!node.nodeValue || !/[۰-۹٠-٩]/.test(node.nodeValue)) return NodeFilter.FILTER_REJECT;
        return node.parentElement?.closest(ignoredTextParents)
          ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
      }
    });
    const textNodes = [];
    while (walker.nextNode()) textNodes.push(walker.currentNode);
    textNodes.forEach(node => { node.nodeValue = latinizeDigits(node.nodeValue); });
  };
  normalizeText(document.body);
  if (document.body && typeof MutationObserver === 'function') {
    const digitObserver = new MutationObserver(records => {
      records.forEach(record => {
        record.addedNodes.forEach(node => {
          if (node.nodeType === Node.TEXT_NODE) {
            if (!node.parentElement?.closest(ignoredTextParents)) node.nodeValue = latinizeDigits(node.nodeValue || '');
          } else if (node.nodeType === Node.ELEMENT_NODE) {
            normalizeText(node);
          }
        });
      });
    });
    digitObserver.observe(document.body, { childList: true, subtree: true });
  }
}
const messages = formMessages[language] || formMessages.en;

// Resolve the form endpoint from this installation's public asset URL so
// contact forms work both at the domain root and in a subdirectory install.
const publicAssetUrl = (() => {
  try {
    const scriptUrl = document.currentScript?.src;
    if (!scriptUrl) return '';
    const url = new URL(scriptUrl, window.location.href);
    const assetSuffix = '/assets/public.js';
    if (url.origin !== window.location.origin || !url.pathname.endsWith(assetSuffix)) return '';
    url.pathname = url.pathname.slice(0, -assetSuffix.length) + '/contact-submit.php';
    url.search = '';
    url.hash = '';
    return url.href;
  } catch (_) {
    return '';
  }
})();

document.querySelectorAll('form.contact-form').forEach(form => {
  if (publicAssetUrl) {
    form.action = publicAssetUrl;
    form.method = 'post';
  }
  form.noValidate = true;
  const status = document.createElement('p');
  status.className = 'contact-form-status';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  form.append(status);

  const honeypot = document.createElement('input');
  honeypot.type = 'text';
  honeypot.name = '_website';
  honeypot.autocomplete = 'off';
  honeypot.tabIndex = -1;
  honeypot.setAttribute('aria-hidden', 'true');
  honeypot.style.cssText = 'position:absolute!important;left:-10000px!important;width:1px!important;height:1px!important;opacity:0!important;';
  form.append(honeypot);

  const localizedMessage = field => {
    const validity = field.validity;
    if (validity.valueMissing) return messages.required;
    if (validity.typeMismatch && field.type === 'email') return messages.email;
    if (validity.typeMismatch && field.type === 'tel') return messages.phone;
    return messages.generic;
  };

  form.addEventListener('input', event => {
    if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || event.target instanceof HTMLSelectElement) {
      event.target.setCustomValidity('');
    }
  });
  form.addEventListener('change', event => {
    if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || event.target instanceof HTMLSelectElement) {
      event.target.setCustomValidity('');
    }
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    status.textContent = '';
    const fields = Array.from(form.querySelectorAll('input, textarea, select')).filter(field => field !== honeypot);
    let firstInvalid = null;
    for (const field of fields) {
      field.setCustomValidity('');
      if (!field.validity.valid) {
        field.setCustomValidity(localizedMessage(field));
        if (!firstInvalid) firstInvalid = field;
      }
    }
    if (firstInvalid) {
      firstInvalid.reportValidity();
      firstInvalid.focus();
      return;
    }

    const submit = form.querySelector('button[type="submit"], input[type="submit"]');
    if (submit) submit.disabled = true;
    status.textContent = messages.sending;
    try {
      const data = new FormData(form);
      data.set('_locale', language);
      const response = await fetch(form.action, {
        method: 'POST',
        body: data,
        headers: {Accept:'application/json', 'X-Requested-With':'XMLHttpRequest'},
        credentials: 'same-origin'
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.message || messages.failed);
      status.textContent = result.message || messages.sent;
      form.reset();
    } catch (error) {
      status.textContent = error instanceof Error && error.message ? error.message : messages.failed;
    } finally {
      if (submit) submit.disabled = false;
    }
  });
});

})();
