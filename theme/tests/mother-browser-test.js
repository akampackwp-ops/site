(() => {
  "use strict";

  const results = document.getElementById("test-results");
  const summary = document.getElementById("test-summary");
  let passed = 0;
  let failed = 0;

  const record = (name, ok, detail = "") => {
    const li = document.createElement("li");
    li.textContent = (ok ? "موفق: " : "ناموفق: ") + name + (detail ? " — " + detail : "");
    li.dataset.testStatus = ok ? "passed" : "failed";
    results.appendChild(li);
    if (ok) passed += 1;
    else failed += 1;
  };

  const root = document.body;
  const el = (id) => document.getElementById(id);
  const hasValidIdRefs = (value) => {
    if (typeof value !== "string") return false;
    const ids = value.split(/[ \t\n\f\r]+/).filter(Boolean);
    const documentIds = [...document.querySelectorAll("[id]")];
    return ids.length > 0 && ids.every((id) =>
      documentIds.filter((node) => node.id === id).length === 1);
  };
  const click = (node) => node.dispatchEvent(new MouseEvent("click", {
    bubbles: true, cancelable: true, view: window
  }));
  const key = (name) => document.dispatchEvent(new KeyboardEvent("keydown", {
    key: name, bubbles: true
  }));

  const run = async () => {
    summary.setAttribute("data-test-complete", "false");
    const motherStylesheet = [...document.querySelectorAll('link[rel="stylesheet"]')]
      .find((link) => new URL(link.href).pathname.endsWith("/mother.css"));
    const cssText = motherStylesheet
      ? await fetch(motherStylesheet.href, { credentials: "same-origin" }).then((response) => {
          if (!response.ok) throw new Error("mother.css HTTP " + response.status);
          return response.text();
        })
      : "";
    const first = el("menu-one-toggle");
    const firstPanel = el("menu-one");
    const second = el("menu-two-toggle");
    const secondPanel = el("menu-two");

    record("بارگذاری CSS مادر", [...document.styleSheets].some((sheet) => {
      try { return sheet.href && new URL(sheet.href).pathname.endsWith("/mother.css"); }
      catch { return false; }
    }));
    record("راه‌اندازی JavaScript مادر", document.documentElement.hasAttribute("data-ui-core-ready"));
    const inlineIcon = el("inline-icon-fixture");
    const inlineIconStyle = inlineIcon ? getComputedStyle(inlineIcon) : null;
    record("نمایش inline SVG با کلاس عمومی ui-icon", !!inlineIconStyle && inlineIconStyle.display === "inline-block" && parseFloat(inlineIconStyle.width) > 0 && inlineIconStyle.stroke !== "none");
    record("راه‌اندازی منوی اول", first.getAttribute("aria-expanded") === "false" && firstPanel.getAttribute("data-ui-open") === "false");
    record("راه‌اندازی منوی دوم مستقل", second.getAttribute("aria-expanded") === "false" && secondPanel.getAttribute("data-ui-open") === "false");
    record("پذیرش فاصله‌های پیرامون aria-controls تک‌هدفه",
      second.getAttribute("data-ui-menu-ready") === "true" &&
      secondPanel.getAttribute("data-ui-menu-ready") === "true");

    click(first);
    record("باز شدن منوی اول", first.getAttribute("aria-expanded") === "true" && firstPanel.getAttribute("data-ui-open") === "true");
    click(second);
    record("استقلال دو منو", first.getAttribute("aria-expanded") === "true" && second.getAttribute("aria-expanded") === "true",
      "اول=" + first.getAttribute("aria-expanded") + "، دوم=" + second.getAttribute("aria-expanded"));
    click(el("outside-control"));
    record("بسته شدن با کلیک بیرون", first.getAttribute("aria-expanded") === "false" && second.getAttribute("aria-expanded") === "false");

    const childMenuToggle = el("menu-child-toggle");
    const childMenuLink = el("menu-child-link");
    const childMenuPanel = el("menu-child-panel");
    click(first);
    click(childMenuToggle);
    childMenuLink.focus();
    key("Escape");
    record("Escape ابتدا منوی داخلی را می‌بندد",
      childMenuToggle.getAttribute("aria-expanded") === "false" &&
      childMenuPanel.getAttribute("data-ui-open") === "false" &&
      first.getAttribute("aria-expanded") === "true" &&
      document.activeElement === childMenuToggle);
    key("Escape");
    record("Escape بعدی منوی والد را می‌بندد",
      first.getAttribute("aria-expanded") === "false" &&
      document.activeElement === first);

    click(first);
    click(childMenuToggle);
    childMenuLink.focus();
    childMenuPanel.dispatchEvent(new FocusEvent("focusout", {
      bubbles: true, relatedTarget: firstPanel.querySelector("a")
    }));
    record("بسته‌شدن منوی فرزند با حفظ منوی والد هنگام انتقال فوکوس",
      childMenuToggle.getAttribute("aria-expanded") === "false" &&
      childMenuPanel.getAttribute("data-ui-open") === "false" &&
      first.getAttribute("aria-expanded") === "true" &&
      firstPanel.getAttribute("data-ui-open") === "true");
    click(el("outside-control"));

    click(first);
    click(childMenuToggle);
    childMenuLink.focus();
    childMenuPanel.dispatchEvent(new FocusEvent("focusout", {
      bubbles: true, relatedTarget: el("outside-control")
    }));
    record("بسته‌شدن هم‌زمان منوی فرزند و والد هنگام خروج فوکوس از هر دو",
      childMenuToggle.getAttribute("aria-expanded") === "false" &&
      childMenuPanel.getAttribute("data-ui-open") === "false" &&
      first.getAttribute("aria-expanded") === "false" &&
      firstPanel.getAttribute("data-ui-open") === "false");

    first.focus();
    click(first);
    key("Escape");
    record("بسته شدن با Escape و بازگشت فوکوس", first.getAttribute("aria-expanded") === "false" && document.activeElement === first);

    click(first);
    click(second);
    firstPanel.querySelector("a").focus();
    key("Escape");
    record("Escape فقط منوی دارای فوکوس را می‌بندد",
      first.getAttribute("aria-expanded") === "false" && second.getAttribute("aria-expanded") === "true");
    click(el("outside-control"));

    const nestedToggle = el("menu-nested-toggle");
    const nestedPanel = el("menu-nested-panel");
    const nestedInner = el("menu-nested-inner");
    click(first);
    click(nestedToggle);
    nestedInner.focus();
    key("Escape");
    record("Escape ابتدا افشاسازی تو در تو را می‌بندد",
      nestedPanel.hidden && nestedToggle.getAttribute("aria-expanded") === "false" &&
      first.getAttribute("aria-expanded") === "true" && document.activeElement === nestedToggle);
    key("Escape");
    record("Escape بعدی منوی والد را می‌بندد",
      first.getAttribute("aria-expanded") === "false" && document.activeElement === first);

    // انتقال فوکوس میان دکمه و پنل نباید منو را زودتر ببندد.
    click(first);
    firstPanel.querySelector("a").focus();
    record("ماندن منو هنگام انتقال فوکوس به پنل",
      first.getAttribute("aria-expanded") === "true" && firstPanel.getAttribute("data-ui-open") === "true");
    el("outside-control").focus();
    record("بسته‌شدن منو پس از خروج فوکوس از پنل",
      first.getAttribute("aria-expanded") === "false" && firstPanel.getAttribute("data-ui-open") === "false");

    click(first);
    click(nestedToggle);
    click(el("outside-control"));
    record("کلیک بیرون همه لایه‌های باز را می‌بندد",
      first.getAttribute("aria-expanded") === "false" && nestedPanel.hidden &&
      nestedToggle.getAttribute("aria-expanded") === "false");

    click(first);
    click(firstPanel.querySelector("a"));
    record("بسته شدن پس از انتخاب لینک", first.getAttribute("aria-expanded") === "false");

    click(first);
    first.dispatchEvent(new FocusEvent("focusout", {
      bubbles: true, relatedTarget: firstPanel.querySelector("a")
    }));
    record("حفظ منو در focusout شبیه‌سازی‌شده به پنل", first.getAttribute("aria-expanded") === "true");
    firstPanel.dispatchEvent(new FocusEvent("focusout", {
      bubbles: true, relatedTarget: el("outside-control")
    }));
    record("بسته شدن در focusout شبیه‌سازی‌شده به بیرون", first.getAttribute("aria-expanded") === "false");

    click(first);
    first.dispatchEvent(new FocusEvent("focusout", {
      bubbles: true, relatedTarget: null
    }));
    record("بسته شدن منو هنگام خروج فوکوس از سند",
      first.getAttribute("aria-expanded") === "false" &&
      firstPanel.getAttribute("data-ui-open") === "false");

    // آزمون افشاسازی: Escape از داخل پنل و کلیک بیرون باید پنل را ببندند.
    const disclosure = el("disclosure-toggle");
    const disclosurePanel = el("disclosure-panel");
    click(disclosure);
    record("باز شدن پنل افشاسازی", disclosure.getAttribute("aria-expanded") === "true" && !disclosurePanel.hidden,
      "expanded=" + disclosure.getAttribute("aria-expanded") + "، hidden=" + disclosurePanel.hidden + "، controls=" + JSON.stringify(disclosure.getAttribute("aria-controls")));
    record("پذیرش فاصله‌های پیرامون aria-controls افشاسازی",
      disclosure.getAttribute("aria-expanded") === "true" && !disclosurePanel.hidden,
      "expanded=" + disclosure.getAttribute("aria-expanded") + "، hidden=" + disclosurePanel.hidden);
    click(el("disclosure-inner-control"));
    record("باز ماندن افشاسازی پس از کلیک داخلی", disclosure.getAttribute("aria-expanded") === "true" && !disclosurePanel.hidden);
    el("disclosure-inner-control").focus();
    key("Escape");
    record("بسته شدن افشاسازی با Escape و بازگشت فوکوس", disclosure.getAttribute("aria-expanded") === "false" && disclosurePanel.hidden && document.activeElement === disclosure);
    click(disclosure);
    const nestedDisclosure = el("nested-disclosure-toggle");
    const nestedDisclosurePanel = el("nested-disclosure-panel");
    const nestedDisclosureInner = el("nested-disclosure-inner");
    click(nestedDisclosure);
    nestedDisclosureInner.focus();
    key("Escape");
    record("Escape داخلی‌ترین disclosure را ابتدا می‌بندد",
      nestedDisclosurePanel.hidden &&
      nestedDisclosure.getAttribute("aria-expanded") === "false" &&
      disclosure.getAttribute("aria-expanded") === "true" &&
      document.activeElement === nestedDisclosure);
    key("Escape");
    record("Escape بعدی disclosure والد را می‌بندد",
      disclosurePanel.hidden &&
      disclosure.getAttribute("aria-expanded") === "false" &&
      document.activeElement === disclosure);
    click(disclosure);
    click(nestedDisclosure);
    click(el("outside-control"));
    record("کلیک بیرون disclosureهای تو در تو را می‌بندد",
      disclosure.getAttribute("aria-expanded") === "false" &&
      nestedDisclosure.getAttribute("aria-expanded") === "false" &&
      disclosurePanel.hidden && nestedDisclosurePanel.hidden);

    const passwordToggle = el("password-toggle");
    const passwordInput = el("test-password");
    click(passwordToggle);
    record("نمایش رمز با کنترل معتبر",
      passwordInput.type === "text" && passwordToggle.getAttribute("aria-pressed") === "true" &&
      passwordToggle.getAttribute("aria-label") === "پنهان کردن رمز عبور",
      "type=" + passwordInput.type + "، pressed=" + passwordToggle.getAttribute("aria-pressed") + "، controls=" + JSON.stringify(passwordToggle.getAttribute("aria-controls")));
    record("پذیرش فاصله‌های پیرامون aria-controls کنترل رمز",
      passwordInput.type === "text" && passwordToggle.getAttribute("aria-pressed") === "true");
    click(passwordToggle);
    record("بازگشت رمز به حالت پنهان",
      passwordInput.type === "password" && passwordToggle.getAttribute("aria-pressed") === "false" &&
      passwordToggle.getAttribute("aria-label") === "نمایش رمز عبور");

    click(el("invalid-toggle"));
    record("نادیده گرفتن پنل ناموجود", el("invalid-toggle").getAttribute("aria-expanded") === "false");
    record("وجود fixtureهای شناسه تکراری برای هر سه کنترل",
      document.querySelectorAll('[id="duplicate-panel"]').length === 2 &&
      document.querySelectorAll('[id="duplicate-disclosure-panel"]').length === 2 &&
      document.querySelectorAll('[id="duplicate-password-input"]').length === 2);
    click(el("duplicate-toggle"));
    record("نادیده گرفتن شناسه تکراری", el("duplicate-toggle").getAttribute("aria-expanded") === "false");

    click(el("duplicate-disclosure-toggle"));
    record("رد disclosure با شناسه مقصد تکراری",
      el("duplicate-disclosure-toggle").getAttribute("aria-expanded") === "false" &&
      el("duplicate-disclosure-panel").hidden);
    click(el("duplicate-password-toggle"));
    record("رد کنترل رمز با شناسه مقصد تکراری",
      el("duplicate-password-toggle").getAttribute("aria-pressed") === null &&
      el("duplicate-password-input").type === "password");

    const script = document.createElement("script");
    script.src = "../js/mother.js";
    await new Promise((resolve, reject) => {
      script.onload = resolve;
      script.onerror = reject;
      document.head.appendChild(script);
    });
    click(first);
    record("بارگذاری دوباره بدون listener تکراری", first.getAttribute("aria-expanded") === "true");
    click(first);
    record("بسته شدن عادی پس از بارگذاری دوباره", first.getAttribute("aria-expanded") === "false");

    click(passwordToggle);
    record("بارگذاری دوباره بدون listener تکراری در کنترل رمز",
      passwordInput.type === "text" &&
      passwordToggle.getAttribute("aria-pressed") === "true");
    click(passwordToggle);
    record("کنترل رمز پس از بارگذاری دوباره همچنان یک‌بار تغییر می‌کند",
      passwordInput.type === "password" &&
      passwordToggle.getAttribute("aria-pressed") === "false");

    const readyMenus = document.querySelectorAll('[data-ui-menu-toggle][data-ui-menu-ready="true"]').length;
    record("آماده‌سازی منو بدون ریشه اجباری", readyMenus === 3, "منوی آماده: " + readyMenus);
    record("رد کنترل منوی فاقد پنل معتبر",
      el("invalid-toggle").getAttribute("data-ui-menu-ready") !== "true");
    record("رد چندمقصد برای قرارداد کنترل تک‌پنلی",
      el("multi-target-toggle").getAttribute("data-ui-menu-ready") !== "true");
    record("رد NBSP به‌عنوان جداکننده aria-controls",
      el("nbsp-target-toggle").getAttribute("data-ui-menu-ready") !== "true");
    record("رد کنترل منوی دارای شناسه مقصد تکراری",
      el("duplicate-toggle").getAttribute("data-ui-menu-ready") !== "true");
    click(el("invalid-disclosure-toggle"));
    record("رد افشاسازی با نوع پنل نامعتبر",
      el("invalid-disclosure-toggle").getAttribute("aria-expanded") === "false");
    click(el("invalid-password-toggle"));
    record("رد کنترل رمز با مقصد غیرورودی",
      el("not-an-input").tagName === "DIV" &&
      !el("invalid-password-toggle").hasAttribute("aria-pressed"));
    click(el("invalid-password-type-toggle"));
    record("رد کنترل رمز با نوع ورودی نامعتبر",
      el("number-password-input").type === "number" &&
      !el("invalid-password-type-toggle").hasAttribute("aria-pressed"));
    record("رد کنترل منوی غیر دکمه‌ای",
      !el("non-button-menu-toggle").hasAttribute("data-ui-menu-ready"));
    click(el("non-button-disclosure-toggle"));
    record("رد کنترل افشاسازی غیر دکمه‌ای",
      el("non-button-disclosure-toggle").getAttribute("aria-expanded") === "false" &&
      el("non-button-disclosure-panel").hidden);
    click(el("non-button-password-toggle"));
    record("رد کنترل رمز غیر دکمه‌ای",
      el("test-password").type === "password" &&
      !el("non-button-password-toggle").hasAttribute("aria-pressed"));
    click(el("missing-disclosure-target"));
    click(el("empty-disclosure-target"));
    record("رد disclosure با مقصد ناموجود یا خالی",
      el("missing-disclosure-target").getAttribute("aria-expanded") === "false" &&
      el("empty-disclosure-target").getAttribute("aria-expanded") === "false");

    click(el("missing-password-target"));
    click(el("empty-password-target"));
    record("رد کنترل رمز با مقصد ناموجود یا خالی",
      !el("missing-password-target").hasAttribute("aria-pressed") &&
      !el("empty-password-target").hasAttribute("aria-pressed"));

    const visiblePassword = el("initially-visible-password");
    const visiblePasswordToggle = el("initially-visible-password-toggle");
    record("تشخیص وضعیت اولیه فیلد رمز قابل مشاهده",
      visiblePassword.type === "text" &&
      visiblePasswordToggle.getAttribute("aria-pressed") === "true" &&
      visiblePasswordToggle.getAttribute("aria-label") === "پنهان کردن رمز عبور");
    click(visiblePasswordToggle);
    record("پنهان‌سازی فیلد رمز با وضعیت اولیه قابل مشاهده",
      visiblePassword.type === "password" &&
      visiblePasswordToggle.getAttribute("aria-pressed") === "false" &&
      visiblePasswordToggle.getAttribute("aria-label") === "نمایش رمز عبور");
    click(visiblePasswordToggle);
    record("نمایش دوباره فیلد رمز پس از پنهان‌سازی",
      visiblePassword.type === "text" &&
      visiblePasswordToggle.getAttribute("aria-pressed") === "true" &&
      visiblePasswordToggle.getAttribute("aria-label") === "پنهان کردن رمز عبور");

    const h1Count = document.querySelectorAll("body h1").length;
    record("وجود یک عنوان اصلی در fixture", h1Count === 1, "تعداد H1: " + h1Count);
    const mainCount = document.querySelectorAll("body main").length;
    record("وجود یک landmark اصلی", mainCount === 1, "تعداد main: " + mainCount);
    const skipLink = document.querySelector("body .ui-skip-link");
    const skipTarget = el("main-content");
    record("پیوند پرش به مقصد یکتای محتوای اصلی",
      !!skipLink && skipLink.getAttribute("href") === "#main-content" &&
      !!skipTarget && document.querySelectorAll('[id="main-content"]').length === 1);
    record("مقصد پیوند پرش بدون افزودن توقف Tab مستقل فوکوس‌پذیر است",
      !!skipTarget && skipTarget.tabIndex === -1);
    record("جهت نوشتار مستقل LTR", getComputedStyle(el("direction-check")).direction === "ltr");
    record("وراثت جهت RTL ریشه", getComputedStyle(document.body).direction === "rtl");

    const hasValidAnchorTarget = (anchor) => {
      try {
        const targetId = decodeURIComponent(anchor.hash.slice(1));
        return !!targetId && !!document.getElementById(targetId);
      } catch {
        return false;
      }
    };
    const brokenAnchors = [...document.querySelectorAll('body a[href^="#"]')]
      .filter((anchor) => !hasValidAnchorTarget(anchor));
    record("صحت مقصد پیوندهای داخلی", brokenAnchors.length === 0, "پیوند خراب: " + brokenAnchors.length);
    const malformedAnchor = document.createElement("a");
    malformedAnchor.href = "#bad%";
    record("مدیریت امن شناسه با کدگذاری ناقص", !hasValidAnchorTarget(malformedAnchor));

    const unnamedControls = [...document.querySelectorAll("body button, body a[href], body input, body select, body textarea")]
      .filter((node) => !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"))
      .filter((node) => !(node.getAttribute("aria-label") || node.getAttribute("aria-labelledby") || node.textContent.trim() || node.labels?.length));
    record("نام قابل دسترس کنترل‌ها", unnamedControls.length === 0, "کنترل بی‌نام: " + unnamedControls.length);

    record("رد فهرست خالی IDREF", !hasValidIdRefs("") && !hasValidIdRefs("   \t\n"));
    record("پذیرش چند IDREF معتبر", hasValidIdRefs("direction-check test-target"));
    record("پذیرش تکرار یک شناسه یکتا در فهرست IDREF",
      hasValidIdRefs("direction-check direction-check"));
    record("پذیرش جداکننده‌های مختلف و شناسه تکراری در IDREF",
      hasValidIdRefs("direction-check\ttest-target\ndirection-check"));
    record("پذیرش جداکننده‌های ASCII شامل form feed و carriage return",
      hasValidIdRefs("direction-check\ftest-target\rdirection-check"));
    record("رد فاصله یونی‌کد NBSP به‌عنوان جداکننده IDREF",
      !hasValidIdRefs("direction-check\u00a0test-target"));
    record("حساسیت حروف در شناسه‌های IDREF",
      !hasValidIdRefs("Direction-check"));
    record("رد IDREF معتبر همراه مقصد ناموجود", !hasValidIdRefs("direction-check missing-idref-target"));
    const duplicatePanelIdCount = [...document.querySelectorAll("[id]")].filter((node) => node.id === "duplicate-panel").length;
    record("وجود fixture واقعی شناسه تکراری", duplicatePanelIdCount === 2,
      "تعداد عناصر duplicate-panel: " + duplicatePanelIdCount);
    const duplicateToggleControls = el("duplicate-toggle").getAttribute("aria-controls");
    record("رد IDREF با مقصد دارای شناسه تکراری",
      duplicatePanelIdCount === 2 && duplicateToggleControls === "duplicate-panel" &&
      !hasValidIdRefs(duplicateToggleControls));
    record("رد ترکیب مقصد یکتا و مقصد تکراری در IDREF",
      !hasValidIdRefs("direction-check duplicate-panel"));
    record("رد IDREF خالی با وجود شناسه خالی در سند", !hasValidIdRefs(""));
    const invalidLabelledBy = [...document.querySelectorAll("body [aria-labelledby]")]
      .filter((node) => !hasValidIdRefs(node.getAttribute("aria-labelledby")));
    const invalidLabelledByFixture = el("invalid-labelledby-fixture");
    record("اعتبارسنجی تمام شناسه‌های aria-labelledby",
      invalidLabelledBy.length === 1 && invalidLabelledBy[0] === invalidLabelledByFixture,
      "ارجاع نامعتبر aria-labelledby: " + invalidLabelledBy.length);

    const invalidDescribedBy = [...document.querySelectorAll("body [aria-describedby]")]
      .filter((node) => !hasValidIdRefs(node.getAttribute("aria-describedby")));
    const invalidDescribedByFixture = el("invalid-describedby-fixture");
    record("اعتبارسنجی تمام شناسه‌های aria-describedby",
      invalidDescribedBy.length === 1 && invalidDescribedBy[0] === invalidDescribedByFixture,
      "ارجاع نامعتبر aria-describedby: " + invalidDescribedBy.length);

    const shortTargets = [...document.querySelectorAll("body button, body input, body select, body textarea, body a[href].ui-button")]
      .filter((node) => !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"))
      .filter((node) => {
        if (node.matches('input[type="checkbox"], input[type="radio"]')) {
          const labelRect = node.labels?.[0]?.getBoundingClientRect();
          if (labelRect && labelRect.width >= 44 && labelRect.height >= 44) return false;
        }
        if (node.tagName === "A" && getComputedStyle(node).display === "inline") return false;
        const rect = node.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0 && (rect.width < 44 || rect.height < 44);
      });
    record("حداقل اندازه هدف تعاملی 44px در fixture", shortTargets.length === 0,
      "هدف کوچک: " + shortTargets.map((node) => {
        const rect = node.getBoundingClientRect();
        return (node.id || node.tagName.toLowerCase()) + "=" + rect.width.toFixed(1) + "x" + rect.height.toFixed(1);
      }).join("، "));


    const auditNodes190 = [...document.querySelectorAll("body *")].filter((node) =>
      !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"));
    const positiveTabindex190 = auditNodes190.filter((node) =>
      node.hasAttribute("tabindex") && Number(node.getAttribute("tabindex")) > 0);
    record("پرهیز از ترتیب فوکوس مصنوعی", positiveTabindex190.length === 0, "tabindex مثبت: " + positiveTabindex190.length);
    const implicitButtons190 = auditNodes190.filter((node) => node.tagName === "BUTTON" && !node.hasAttribute("type"));
    record("تعیین صریح نوع دکمه‌ها", implicitButtons190.length === 0, "دکمه بدون type: " + implicitButtons190.length);
    const unsafeBlankLinks190 = auditNodes190.filter((node) => node.tagName === "A" && node.target === "_blank" && !/(^|\s)noopener(\s|$)/i.test(node.rel));
    record("ایمنی پیوندهای پنجره جدید", unsafeBlankLinks190.length === 0, "پیوند بدون noopener: " + unsafeBlankLinks190.length);
    const untitledFrames190 = auditNodes190.filter((node) => node.tagName === "IFRAME" && !node.getAttribute("title")?.trim());
    record("عنوان قابل دسترس iframeها", untitledFrames190.length === 0, "iframe بی‌عنوان: " + untitledFrames190.length);
    const invalidAriaRefs190 = auditNodes190.filter((node) => node.id !== "invalid-toggle" && ["aria-labelledby", "aria-describedby", "aria-controls"].some((attribute) => node.hasAttribute(attribute) && !hasValidIdRefs(node.getAttribute(attribute))));
    record("صحت ارجاع‌های ARIA", invalidAriaRefs190.length === 0, "ارجاع نامعتبر: " + invalidAriaRefs190.length);
    const hiddenFocusable190 = [...document.querySelectorAll("body [aria-hidden='true']")].flatMap((node) => [...node.querySelectorAll("a[href], button, input, select, textarea, [tabindex]")]).filter((node) => node.getAttribute("tabindex") !== "-1" && !node.disabled && !node.closest("[hidden]"));
    record("عدم پنهان‌سازی کنترل فوکوس‌پذیر با aria-hidden", hiddenFocusable190.length === 0, "کنترل فوکوس‌پذیر: " + hiddenFocusable190.length);
    const unlabeledFields190 = auditNodes190.filter((node) => ["INPUT", "SELECT", "TEXTAREA"].includes(node.tagName) && !["hidden", "submit", "button", "reset"].includes(node.type) && !node.labels?.length && !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby"));
    record("برچسب‌گذاری فیلدهای فرم", unlabeledFields190.length === 0, "فیلد بی‌برچسب: " + unlabeledFields190.length);
    const unnamedSvg190 = [...document.querySelectorAll("body svg")].filter((node) => !node.closest("[aria-hidden='true']") && !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby") && !node.querySelector("title"));
    record("نام یا تزئینی‌بودن SVG", unnamedSvg190.length === 0, "SVG بی‌نام: " + unnamedSvg190.length);
    const invalidImageSizes190 = [...document.querySelectorAll("body img")].filter((node) => !node.hasAttribute("width") && !node.hasAttribute("height") && !node.closest("[style*='aspect-ratio']") && !node.matches("[data-test-no-dimensions]"));
    record("رزرو فضای تصاویر", invalidImageSizes190.length === 0, "تصویر بدون ابعاد ذاتی: " + invalidImageSizes190.length);
    const clippedGridChildren190 = [...document.querySelectorAll("body .ui-grade > *, body .ui-split > *")].filter((node) => parseFloat(getComputedStyle(node).minInlineSize) > 0);
    record("امکان کوچک‌شدن فرزندان گرید", clippedGridChildren190.length === 0, "فرزند با min-width غیرصفر: " + clippedGridChildren190.length);
    const flexibleLayoutChildren190 = [...root.querySelectorAll(".ui-cluster > *, .ui-stack > *")];
    const invalidFlexibleLayoutChildren190 = flexibleLayoutChildren190.filter((node) =>
      getComputedStyle(node).minInlineSize !== "0px");
    record("اندازه منطقی فرزندان stack و cluster", invalidFlexibleLayoutChildren190.length === 0,
      "فرزند با min-inline-size نامعتبر: " + invalidFlexibleLayoutChildren190.length);


    const viewportMeta200 = document.querySelector('meta[name="viewport"]')?.content || "";
    record("حفظ امکان بزرگ‌نمایی صفحه", !/(?:user-scalable\s*=\s*no|maximum-scale\s*=\s*1(?:\.0+)?\s*(?:,|$))/i.test(viewportMeta200), viewportMeta200);
    record("زبان معتبر سند", !!document.documentElement.lang.trim() && /^[a-z]{2,3}(?:-[a-z0-9]+)*$/i.test(document.documentElement.lang));
    const headingLevels200 = [...document.querySelectorAll("body main h1, body main h2, body main h3, body main h4, body main h5, body main h6")].map((node) => Number(node.tagName.slice(1)));
    const headingJumps200 = headingLevels200.some((level, index) => index > 0 && level > headingLevels200[index - 1] + 1);
    record("ترتیب منطقی سطح تیترها", !headingJumps200, "سطوح: " + headingLevels200.join("، "));
    const unnamedLinks200 = [...document.querySelectorAll("body a[href]")].filter((node) => !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby") && !node.textContent.trim() && !node.querySelector("img[alt], svg[aria-label], svg title"));
    record("نام قابل دسترس پیوندها", unnamedLinks200.length === 0, "پیوند بی‌نام: " + unnamedLinks200.length);
    const unscopedHeaders200 = [...document.querySelectorAll("body table th")].filter((node) => !["row", "col", "rowgroup", "colgroup"].includes(node.getAttribute("scope")));
    record("تعیین scope برای سرستون‌های جدول", unscopedHeaders200.length === 0, "سرستون بدون scope: " + unscopedHeaders200.length);
    const missingAlt200 = [...document.querySelectorAll("body img")].filter((node) => !node.hasAttribute("alt"));
    record("وجود ویژگی alt برای تصاویر", missingAlt200.length === 0, "تصویر بدون alt: " + missingAlt200.length);
    const untitledFrames200 = [...document.querySelectorAll("body iframe")].filter((node) => !node.title.trim());
    record("عنوان قاب‌های تعبیه‌شده", untitledFrames200.length === 0, "iframe بی‌عنوان: " + untitledFrames200.length);
    const unnamedSvg200 = [...document.querySelectorAll("body svg")].filter((node) => !node.closest("[aria-hidden='true']") && !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby") && !node.querySelector("title"));
    record("تعریف SVG تزئینی یا دارای نام", unnamedSvg200.length === 0, "SVG نامشخص: " + unnamedSvg200.length);
    const focusRule200 = [...document.styleSheets].some((sheet) => { try { return [...sheet.cssRules].some((rule) => rule.selectorText?.includes(":focus-visible") && rule.style?.outline); } catch { return false; } });
    record("وجود قاعده نمایانگر فوکوس", focusRule200);
    const mediaOverflow200 = [...document.querySelectorAll("body img, body video, body iframe, body canvas, body svg")].filter((node) => {
      const rect = node.getBoundingClientRect();
      const parent = node.parentElement?.getBoundingClientRect();
      return rect.width > 0 && parent && rect.width > parent.width + 1;
    });
    record("عدم تجاوز رسانه از عرض والد", mediaOverflow200.length === 0, "رسانه خارج از والد: " + mediaOverflow200.length);

    // ۲۰۱ تا ۲۱۰: ممیزی تکمیلی کنتراست، landmark و پیوندها.
    const parseColor210 = (value) => {
      const normalized = value.trim().toLowerCase();
      const hex = normalized.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
      if (hex) {
        const raw = hex[1].length === 3 ? hex[1].split("").map((part) => part + part).join("") : hex[1];
        return [0, 2, 4].map((index) => parseInt(raw.slice(index, index + 2), 16));
      }
      const rgb = normalized.match(/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/);
      return rgb ? rgb.slice(1, 4).map(Number) : null;
    };
    const luminance210 = (color) => {
      const channels = color.map((channel) => {
        const value = channel / 255;
        return value <= 0.04045 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
      });
      return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
    };
    const contrast210 = (foreground, background) => {
      const a = parseColor210(foreground);
      const b = parseColor210(background);
      if (!a || !b) return 0;
      const values = [luminance210(a), luminance210(b)].sort((x, y) => y - x);
      return (values[0] + 0.05) / (values[1] + 0.05);
    };
    const rootStyle210 = getComputedStyle(document.querySelector("body"));
    const surface210 = rootStyle210.getPropertyValue("--theme-surface").trim() || "#ffffff";
    [["متن اصلی", "--theme-text"], ["رنگ اصلی", "--theme-primary"], ["رنگ تیره", "--theme-ink"], ["متن کم‌رنگ", "--theme-muted"]].forEach(([label, token]) => {
      const ratio = contrast210(rootStyle210.getPropertyValue(token), surface210);
      record("کنتراست WCAG AA — " + label, ratio >= 4.5, "نسبت: " + ratio.toFixed(2) + ":1");
    });
    const unnamedNav210 = [...document.querySelectorAll("body nav")]
      .filter((node) => !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"))
      .filter((node) => !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby"));
    record("نام‌گذاری landmarkهای ناوبری", unnamedNav210.length === 0, "ناوبری بی‌نام: " + unnamedNav210.length);
    const unnamedSections210 = [...document.querySelectorAll("body section")]
      .filter((node) => !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"))
      .filter((node) => !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby"));
    record("نام‌گذاری بخش‌های landmark", unnamedSections210.length === 0, "بخش بی‌نام: " + unnamedSections210.length);
    const emptyHref210 = [...document.querySelectorAll("body a")].filter((node) => !(node.getAttribute("href") || "").trim());
    record("حذف مقصدهای خالی لینک", emptyHref210.length === 0, "پیوند خالی: " + emptyHref210.length);
    const scriptHref210 = [...document.querySelectorAll("body a")].filter((node) => /^javascript:/i.test((node.getAttribute("href") || "").trim()));
    record("منع مقصد javascript در لینک", scriptHref210.length === 0, "پیوند javascript: " + scriptHref210.length);
    const blankLinks210 = [...document.querySelectorAll('body a[target="_blank"]')];
    const missingNoopener210 = blankLinks210.filter((node) => !(node.getAttribute("rel") || "").toLowerCase().split(/\s+/).includes("noopener"));
    const missingNoreferrer210 = blankLinks210.filter((node) => !(node.getAttribute("rel") || "").toLowerCase().split(/\s+/).includes("noreferrer"));
    record("noopener در پیوندهای پنجره جدید", missingNoopener210.length === 0, "پیوند بدون noopener: " + missingNoopener210.length);
    record("noreferrer در پیوندهای پنجره جدید", missingNoreferrer210.length === 0, "پیوند بدون noreferrer: " + missingNoreferrer210.length);

    const checkResponsive = () => {
      const width = window.innerWidth;
      const expectedThree = width <= 767.98 ? 1 : width <= 991.98 ? 2 : 3;
      const expectedFour = width <= 767.98 ? 1 : width <= 991.98 ? 2 : 4;
      const countColumns = (id) => getComputedStyle(el(id)).gridTemplateColumns.split(/\s+/).filter(Boolean).length;
      const three = countColumns("responsive-grid-three");
      const four = countColumns("responsive-grid-four");
      const overflow = document.documentElement.scrollWidth > document.documentElement.clientWidth + 1;
      const container = document.querySelector("body .ui-container");
      const containerWidth = Math.round(container.getBoundingClientRect().width);
      const maxWidth = width >= 2560 ? 1720 : width >= 1600 ? 1480 : 1300;
      const containerOk = containerWidth > 0 && containerWidth <= maxWidth + 1;
      const autoGrid = el("responsive-grid-auto");
      const autoColumns = getComputedStyle(autoGrid).gridTemplateColumns.split(/\s+/).filter(Boolean).length;
      const autoGridOk = autoColumns >= 1 && autoColumns <= 7;
      const uiGrid = el("responsive-ui-grid");
      const uiGridStyle = getComputedStyle(uiGrid);
      const uiGridTracks = uiGridStyle.gridTemplateColumns.split(/\s+/)
        .filter((track) => parseFloat(track) > 0).length;
      const uiGridChildren = [...uiGrid.children];
      const uiGridColumns = new Set(uiGridChildren.map((node) =>
        Math.round(node.getBoundingClientRect().left * 10) / 10)).size;
      const uiGridRect = uiGrid.getBoundingClientRect();
      const uiGridOk = uiGridStyle.display === "grid" &&
        uiGridColumns >= 1 && uiGridColumns <= uiGridChildren.length &&
        uiGridChildren.length === 4 &&
        uiGridChildren.every((node) => {
          const rect = node.getBoundingClientRect();
          return rect.width > 0 && rect.left >= uiGridRect.left - 1 &&
            rect.right <= uiGridRect.right + 1;
        });
      const longContent = el("long-content-test").getBoundingClientRect();
      const longContentOk = longContent.left >= -1 && longContent.right <= width + 1;
      const actionsNode = el("responsive-actions");
      const actions = actionsNode.getBoundingClientRect();
      const actionItems = [...actionsNode.children];
      const actionItemsFit = actionItems.every((node) => {
        const style = getComputedStyle(node);
        const rect = node.getBoundingClientRect();
        return style.minInlineSize === "0px" && style.maxInlineSize !== "none" &&
          rect.left >= actions.left - 1 && rect.right <= actions.right + 1;
      });
      const actionsOk = actions.width <= width + 1 && actions.height > 0 &&
        actionItems.length >= 2 && actionItemsFit;
      const formControls = [...el("responsive-form").querySelectorAll("input, textarea")];
      const formOk = formControls.every((control) => control.getBoundingClientRect().width <= control.parentElement.getBoundingClientRect().width + 1);
      const fileInput = el("responsive-file-input");
      const fileInputRect = fileInput.getBoundingClientRect();
      const fileInputParentRect = fileInput.parentElement.getBoundingClientRect();
      const formActions = el("responsive-form-actions");
      const formActionButtons = [...formActions.querySelectorAll("button")];
      const formActionsRect = formActions.getBoundingClientRect();
      const formActionRects = formActionButtons.map((button) => button.getBoundingClientRect());
      const formActionsOk = formActionButtons.length === 2 &&
        formActionsRect.width <= width + 1 &&
        formActionRects.every((rect) => rect.width > 0 &&
          rect.left >= formActionsRect.left - 1 &&
          rect.right <= formActionsRect.right + 1) &&
        (width <= 479.98
          ? formActionButtons.every((button, index) =>
              getComputedStyle(button).flexBasis === "100%" &&
              Math.abs(formActionRects[index].width - formActionsRect.width) <= 1) &&
            formActionRects[1].top >= formActionRects[0].bottom - 1
          : formActionRects[0].top + 1 >= formActionRects[1].top &&
            formActionRects[1].top + 1 >= formActionRects[0].top);
      const fileInputStyle = getComputedStyle(fileInput);
      const fileInputOk = fileInputStyle.minInlineSize === "0px" &&
        fileInputStyle.maxInlineSize === "100%" &&
        fileInputRect.width <= fileInputParentRect.width + 1 &&
        fileInputRect.left >= fileInputParentRect.left - 1 &&
        fileInputRect.right <= fileInputParentRect.right + 1;
      const formRow = el("responsive-form-row");
      const inputGroup = el("responsive-input-group");
      const inputGroupField = el("responsive-input-group-field");
      const inputGroupAction = el("responsive-input-group-action");
      const inputGroupStyle = getComputedStyle(inputGroup);
      const inputGroupFieldStyle = getComputedStyle(inputGroupField);
      const inputGroupFieldRect = inputGroupField.getBoundingClientRect();
      const inputGroupRect = inputGroup.getBoundingClientRect();
      const inputGroupActionRect = inputGroupAction.getBoundingClientRect();
      const inputGroupActionStyle = getComputedStyle(inputGroupAction);
      const inputGroupOk = inputGroupActionStyle.minInlineSize === "44px" &&
        inputGroupActionStyle.minBlockSize === "44px" &&
        inputGroupStyle.minInlineSize === "0px" &&
        inputGroupFieldStyle.minInlineSize === "0px" &&
        inputGroupStyle.flexWrap === (width <= 767.98 ? "wrap" : "nowrap") &&
        inputGroupFieldRect.width <= inputGroupRect.width + 1 &&
        (width > 767.98 || inputGroupFieldRect.width >= inputGroupRect.width - inputGroupActionRect.width - 10) &&
        inputGroupActionRect.width >= 44 && inputGroupActionRect.height >= 44;
      const formRowColumns = getComputedStyle(formRow).gridTemplateColumns.split(/\s+/).filter(Boolean).length;
      const expectedFormRowColumns = width <= 767.98 ? 1 : 2;
      const formRowChildren = [...formRow.children];
      const formRowOk = formRowColumns === expectedFormRowColumns &&
        formRowChildren.length === 2 &&
        formRowChildren.every((field) => field.getBoundingClientRect().width <= formRow.getBoundingClientRect().width + 1 &&
          field.querySelector("input")?.getBoundingClientRect().width <= field.getBoundingClientRect().width + 1) &&
        el("responsive-form-long-token").getBoundingClientRect().width <= formRowChildren[1].getBoundingClientRect().width + 1 &&
        formRowChildren[1].scrollWidth <= formRowChildren[1].clientWidth + 1;
      const fieldset = el("responsive-fieldset");
      const fieldsetRect = fieldset.getBoundingClientRect();
      const fieldsetLegend = fieldset.querySelector(".ui-fieldset__legend");
      const fieldsetLegendText = el("responsive-fieldset-long-legend");
      const fieldsetStyle = getComputedStyle(fieldset);
      const fieldsetLegendRect = fieldsetLegend.getBoundingClientRect();
      const fieldsetLegendTextRect = fieldsetLegendText.getBoundingClientRect();
      const fieldsetLayoutOk = fieldsetStyle.minInlineSize === "0px" &&
        fieldsetRect.width > 0 && fieldsetRect.left >= -1 && fieldsetRect.right <= width + 1 &&
        fieldsetLegendRect.left >= fieldsetRect.left - 1 && fieldsetLegendRect.right <= fieldsetRect.right + 1 &&
        getComputedStyle(fieldsetLegendText).display === "block" &&
        fieldsetLegendTextRect.width > 0 &&
        fieldsetLegendText.scrollWidth <= fieldsetLegendText.clientWidth + 1 &&
        fieldsetLegend.scrollWidth <= fieldsetLegend.clientWidth + 1;
      const navPanel = el("menu-one").getBoundingClientRect();
      const navOk = navPanel.width <= width + 1;

      const responsiveChecks = {
        noHorizontalOverflow: !overflow,
        threeColumnGrid: three === expectedThree,
        fourColumnGrid: four === expectedFour,
        containerWidth: containerOk,
        autoGrid: autoGridOk,
        reusableUiGrid: uiGridOk,
        longContent: longContentOk,
        actionGroup: actionsOk,
        formControls: formOk,
        fileInput: fileInputOk,
        formRowLayout: formRowOk,
        inputGroupLayout: inputGroupOk,
        formActionsLayout: formActionsOk,
        fieldsetLegendLayout: fieldsetLayoutOk,
        navigation: navOk
      };
      summary.setAttribute("data-responsive-failures",
        Object.entries(responsiveChecks).filter(([, ok]) => !ok).map(([name]) => name).join(","));
      const responsiveValues = Object.values(responsiveChecks);
      const responsivePassed = responsiveValues.filter(Boolean).length;
      const responsiveFailed = responsiveValues.length - responsivePassed;
      const totalPassed = passed + responsivePassed;
      const totalFailed = failed + responsiveFailed;

      summary.textContent = "نتیجه کلی: " + totalPassed + " موفق، " + totalFailed +
        " ناموفق؛ آزمون‌های ثابت: " + passed + "/" + (passed + failed) +
        "؛ معیارهای responsive: " + responsivePassed + "/" + responsiveValues.length +
        "؛ گروه ورودی: " + (inputGroupOk ? "معتبر" : "نامعتبر") +
        "؛ دکمه‌های فرم: " + (formActionsOk ? "معتبر" : "نامعتبر") +
        "؛ عرض: " + width + "px؛ گرید: " + three + "/" + four +
        " ستون؛ سرریز افقی: " + (overflow ? "وجود دارد" : "ندارد") +
        "؛ عرض کانتینر: " + containerWidth + "px.";
      summary.setAttribute("data-test-status", totalFailed ? "failed" : "passed");
      summary.setAttribute("data-responsive-status", responsiveFailed ? "failed" : "passed");
      summary.setAttribute("data-responsive-count", String(responsiveValues.length));
      summary.setAttribute("data-responsive-passed", String(responsivePassed));
      summary.setAttribute("data-responsive-failed", String(responsiveFailed));
      summary.setAttribute("data-viewport-width", String(width));
      summary.setAttribute("data-viewport-class", width >= 2560 ? "4k" : width >= 1600 ? "wide-desktop" : width >= 992 ? "desktop" : width >= 768 ? "tablet" : "mobile");
      summary.setAttribute("data-overflow", overflow ? "true" : "false");
      summary.setAttribute("data-container-status", containerOk ? "passed" : "failed");
      summary.setAttribute("data-auto-grid-status", autoGridOk ? "passed" : "failed");
      summary.setAttribute("data-reusable-ui-grid-status", uiGridOk ? "passed" : "failed");
      summary.setAttribute("data-reusable-ui-grid-columns", String(uiGridColumns));
      summary.setAttribute("data-reusable-ui-grid-detail", JSON.stringify({
        grid: { left: uiGridRect.left, right: uiGridRect.right, width: uiGridRect.width, display: uiGridStyle.display, columns: uiGridColumns, computedTracks: uiGridTracks },
        children: uiGridChildren.map((node) => {
          const rect = node.getBoundingClientRect();
          return { left: rect.left, right: rect.right, width: rect.width, minInlineSize: getComputedStyle(node).minInlineSize };
        })
      }));
      summary.setAttribute("data-long-content-status", longContentOk ? "passed" : "failed");
      summary.setAttribute("data-actions-status", actionsOk ? "passed" : "failed");
      summary.setAttribute("data-form-status", formOk ? "passed" : "failed");
      summary.setAttribute("data-navigation-status", navOk ? "passed" : "failed");
      summary.setAttribute("data-auto-grid-columns", String(autoColumns));
    };

    checkResponsive();
    window.addEventListener("resize", checkResponsive, { passive: true });

    const autoGrid = el("responsive-grid-auto");
    const autoColumns = getComputedStyle(autoGrid).gridTemplateColumns.split(/\s+/).filter(Boolean).length;
    const longContent = el("long-content-test").getBoundingClientRect();
    const actions = el("responsive-actions").getBoundingClientRect();
    const formControls = [...el("responsive-form").querySelectorAll("input, textarea")];
    const formOk = formControls.every((control) => control.getBoundingClientRect().width <= control.parentElement.getBoundingClientRect().width + 1);
    const navPanel = el("menu-one").getBoundingClientRect();
    const tableWrap = el("responsive-table-wrap");
    const tableWrapRect = tableWrap.getBoundingClientRect();
    const tableContained = tableWrapRect.width > 0 &&
      tableWrapRect.left >= -1 && tableWrapRect.right <= window.innerWidth + 1 &&
      tableWrap.scrollWidth > tableWrap.clientWidth;
    record("گرید خودکار بدون عرض نامعتبر", autoColumns >= 1 && autoColumns <= 7, "ستون‌ها: " + autoColumns);
    record("متن و پیوند بلند در محدوده viewport", longContent.left >= -1 && longContent.right <= window.innerWidth + 1);
    record("گروه اقدام در محدوده viewport", actions.width <= window.innerWidth + 1 && actions.height > 0);
    record("کنترل‌های فرم در محدوده والد", formOk);
    record("پنل ناوبری در محدوده viewport", navPanel.width <= window.innerWidth + 1);
    record("جدول عریض در ظرف پیمایش خودش", tableContained);

    const pictureRatio = el("picture-ratio-test");
    const picture = pictureRatio.querySelector("picture");
    const pictureImage = el("picture-ratio-image");
    const pictureFrame = pictureRatio.getBoundingClientRect();
    const pictureRect = picture.getBoundingClientRect();
    const pictureImageRect = pictureImage.getBoundingClientRect();
    const pictureRatioOk = pictureRect.width >= pictureFrame.width - 1 &&
      pictureRect.height >= pictureFrame.height - 1 &&
      pictureImageRect.width >= pictureFrame.width - 1 &&
      pictureImageRect.height >= pictureFrame.height - 1 &&
      getComputedStyle(pictureImage).objectFit === "cover";
    record("تصویر picture قاب نسبت ابعاد را کامل پر می‌کند", pictureRatioOk,
      "قاب: " + Math.round(pictureFrame.width) + "×" + Math.round(pictureFrame.height) +
      "؛ تصویر: " + Math.round(pictureImageRect.width) + "×" + Math.round(pictureImageRect.height));

    const containImage = el("ratio-contain-image");
    const containVariantOk = !!containImage &&
      getComputedStyle(containImage).objectFit === "contain";
    record("اولویت گونه contain در قاب نسبت ابعاد", containVariantOk,
      containImage ? getComputedStyle(containImage).objectFit : "تصویر fixture موجود نیست");

    const directCoverImage = el("direct-cover-ratio-image");
    const directCoverFrame = el("direct-cover-ratio-test").getBoundingClientRect();
    const directCoverRect = directCoverImage.getBoundingClientRect();
    const directCoverOk = getComputedStyle(directCoverImage).objectFit === "cover" &&
      directCoverRect.width >= directCoverFrame.width - 1 &&
      directCoverRect.height >= directCoverFrame.height - 1 &&
      directCoverImage.complete && directCoverImage.naturalWidth === 320;
    record("پوشش قاب برای تصویر مستقیم", directCoverOk,
      "object-fit: " + getComputedStyle(directCoverImage).objectFit);

    const directContainImage = el("direct-contain-ratio-image");
    const directContainFrame = el("direct-contain-ratio-test").getBoundingClientRect();
    const directContainRect = directContainImage.getBoundingClientRect();
    const directContainOk = getComputedStyle(directContainImage).objectFit === "contain" &&
      directContainRect.width >= directContainFrame.width - 1 &&
      directContainRect.height >= directContainFrame.height - 1 &&
      directContainImage.complete && directContainImage.naturalWidth === 320;
    record("حفظ تصویر کامل در قاب مستقیم", directContainOk,
      "object-fit: " + getComputedStyle(directContainImage).objectFit);

    const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    const motionStyle = getComputedStyle(el("small-target-test"));
    const toMilliseconds = (value) => value.split(",").map((item) => {
      const duration = item.trim();
      if (duration.endsWith("ms")) return parseFloat(duration);
      if (duration.endsWith("s")) return parseFloat(duration) * 1000;
      return Infinity;
    });
    const transitionDurations = toMilliseconds(motionStyle.transitionDuration);
    const animationDurations = toMilliseconds(motionStyle.animationDuration);
    const reducedMotionApplied = !reduceMotion || (
      transitionDurations.every((value) => value <= .02) &&
      animationDurations.every((value) => value <= .02) &&
      motionStyle.animationIterationCount.split(",").every((value) => Number(value.trim()) <= 1) &&
      motionStyle.scrollBehavior === "auto"
    );
    record("اعمال کامل تنظیم کاهش حرکت در CSS", reducedMotionApplied,
      reduceMotion ? "transition: " + motionStyle.transitionDuration + "؛ animation: " +
        motionStyle.animationDuration + "؛ iteration: " + motionStyle.animationIterationCount +
        "؛ scroll: " + motionStyle.scrollBehavior : "سیستم کاهش حرکت را درخواست نکرده است");

    if (document.fonts?.load) {
      try {
        const [bodyFaces, headingFaces] = await Promise.all([
          document.fonts.load('400 16px "Dana"', "نمونه متن"),
          document.fonts.load('700 24px "Yekan Bakh"', "نمونه عنوان")
        ]);
        const fontsOk = bodyFaces.length > 0 && headingFaces.length > 0 &&
          document.fonts.check('400 16px "Dana"') && document.fonts.check('700 24px "Yekan Bakh"');
        record("بارگذاری واقعی فونت‌های متن و تیتر", fontsOk,
          "Dana: " + bodyFaces.length + "، Yekan Bakh: " + headingFaces.length);
      } catch (error) {
        record("بارگذاری واقعی فونت‌های متن و تیتر", false, error.message);
      }
    } else {
      record("بارگذاری واقعی فونت‌های متن و تیتر", false, "Font Loading API در این مرورگر موجود نیست");
    }

    const parseColor = (value) => {
      const match = value.trim().match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
      if (!match) return null;
      const hex = match[1].length === 3 ? [...match[1]].map((part) => part + part).join("") : match[1];
      const rgb = hex.match(/../g).map((part) => parseInt(part, 16) / 255);
      return rgb.map((channel) => channel <= .04045 ? channel / 12.92 : ((channel + .055) / 1.055) ** 2.4);
    };
    const luminance = (rgb) => .2126 * rgb[0] + .7152 * rgb[1] + .0722 * rgb[2];
    const contrast = (a, b) => {
      const first = parseColor(a);
      const secondColor = parseColor(b);
      if (!first || !secondColor) return 0;
      const values = [luminance(first), luminance(secondColor)].sort((x, y) => y - x);
      return (values[0] + .05) / (values[1] + .05);
    };
    const styles = getComputedStyle(document.querySelector("body"));
    const surface = styles.getPropertyValue("--theme-surface").trim();
    const contrastResults = ["--theme-text", "--theme-muted", "--theme-ink", "--theme-primary"]
      .map((token) => ({ token, ratio: contrast(styles.getPropertyValue(token), surface) }));
    const contrastOk = contrastResults.every((item) => item.ratio >= 4.5);
    record("کنتراست AA توکن‌های متنی روی سطح اصلی", contrastOk,
      contrastResults.map((item) => item.token + ": " + item.ratio.toFixed(2) + ":1").join("، "));

    const softContrastFixture = el("contrast-soft-fixture");
    const darkContrastFixture = el("contrast-dark-fixture");
    const footerContrastFixture = el("contrast-footer-fixture");
    const fixtureContrast = (fixture) => {
      if (!fixture) return [];
      const background = getComputedStyle(fixture).backgroundColor;
      return [...fixture.querySelectorAll(".ui-muted, .ui-lead, .ui-field__hint, .ui-field__error, .ui-field__required, .ui-field__label, .ui-fieldset__legend, .ui-error, .ui-success, .ui-button--outline, .ui-kicker, .ui-button--text")].map((node) =>
        contrast210(getComputedStyle(node).color, background));
    };
    const softFixtureRatios = fixtureContrast(softContrastFixture);
    const darkFixtureRatios = fixtureContrast(darkContrastFixture);
    const footerFixtureRatios = fixtureContrast(footerContrastFixture);
    const darkInvalidField = el("dark-invalid-field-fixture");
    const footerInvalidField = el("footer-invalid-field-fixture");
    const invalidFieldBorderContrast = (field, fixture) => field && fixture
      ? contrast210(getComputedStyle(field).borderTopColor, getComputedStyle(fixture).backgroundColor)
      : 0;
    const darkInvalidBorderRatio = invalidFieldBorderContrast(darkInvalidField, darkContrastFixture);
    const footerInvalidBorderRatio = invalidFieldBorderContrast(footerInvalidField, footerContrastFixture);
    record("کنتراست مرز فیلد نامعتبر در سطح تیره",
      !!darkInvalidField && getComputedStyle(darkInvalidField).borderTopColor === "rgb(255, 180, 169)" && darkInvalidBorderRatio >= 3,
      darkInvalidBorderRatio.toFixed(2) + ":1");
    record("کنتراست مرز فیلد نامعتبر در پابرگ",
      !!footerInvalidField && getComputedStyle(footerInvalidField).borderTopColor === "rgb(255, 180, 169)" && footerInvalidBorderRatio >= 3,
      footerInvalidBorderRatio.toFixed(2) + ":1");
    const checkFocusContrast = (control, fixture) => {
      if (!control || !fixture) return { color: "", ratio: 0 };
      control.focus({ preventScroll: true });
      const outline = getComputedStyle(control.closest("label")).outlineColor;
      control.blur();
      return { color: outline, ratio: contrast210(outline, getComputedStyle(fixture).backgroundColor) };
    };
    const darkCheckFocus = el("dark-check-focus-fixture");
    const footerCheckFocus = el("footer-check-focus-fixture");
    const darkCheckFocusResult = checkFocusContrast(darkCheckFocus, darkContrastFixture);
    const footerCheckFocusResult = checkFocusContrast(footerCheckFocus, footerContrastFixture);
    record("کنتراست حلقه فوکوس چک‌لیست در سطح تیره",
      !!darkCheckFocus && darkCheckFocusResult.color === "rgb(143, 214, 212)" && darkCheckFocusResult.ratio >= 3,
      darkCheckFocusResult.ratio.toFixed(2) + ":1");
    record("کنتراست حلقه فوکوس چک‌لیست در پابرگ",
      !!footerCheckFocus && footerCheckFocusResult.color === "rgb(143, 214, 212)" && footerCheckFocusResult.ratio >= 3,
      footerCheckFocusResult.ratio.toFixed(2) + ":1");
    const darkLinkFocus = el("dark-link-focus-fixture");
    const footerLinkFocus = el("footer-link-focus-fixture");
    const linkFocusContrast = (link, fixture) => {
      if (!link || !fixture) return { color: "", ratio: 0 };
      link.focus({ preventScroll: true });
      const outline = getComputedStyle(link).outlineColor;
      link.blur();
      return { color: outline, ratio: contrast210(outline, getComputedStyle(fixture).backgroundColor) };
    };
    const darkLinkFocusResult = linkFocusContrast(darkLinkFocus, darkContrastFixture);
    const footerLinkFocusResult = linkFocusContrast(footerLinkFocus, footerContrastFixture);
    record("کنتراست حلقه فوکوس پیوند در سطح تیره",
      !!darkLinkFocus && darkLinkFocusResult.color === "rgb(143, 214, 212)" && darkLinkFocusResult.ratio >= 3,
      darkLinkFocusResult.ratio.toFixed(2) + ":1");
    record("کنتراست حلقه فوکوس پیوند در پابرگ",
      !!footerLinkFocus && footerLinkFocusResult.color === "rgb(143, 214, 212)" && footerLinkFocusResult.ratio >= 3,
      footerLinkFocusResult.ratio.toFixed(2) + ":1");
    const darkSummaryFocus = el("dark-summary-focus-fixture");
    const footerSummaryFocus = el("footer-summary-focus-fixture");
    const summaryFocusContrast = (summaryControl, fixture) => {
      if (!summaryControl || !fixture) return { color: "", ratio: 0 };
      summaryControl.focus({ preventScroll: true });
      const outline = getComputedStyle(summaryControl).outlineColor;
      summaryControl.blur();
      return { color: outline, ratio: contrast210(outline, getComputedStyle(fixture).backgroundColor) };
    };
    const darkSummaryFocusResult = summaryFocusContrast(darkSummaryFocus, darkContrastFixture);
    const footerSummaryFocusResult = summaryFocusContrast(footerSummaryFocus, footerContrastFixture);
    record("کنتراست حلقه فوکوس summary در سطح تیره",
      !!darkSummaryFocus && darkSummaryFocusResult.color === "rgb(143, 214, 212)" && darkSummaryFocusResult.ratio >= 3,
      darkSummaryFocusResult.ratio.toFixed(2) + ":1");
    record("کنتراست حلقه فوکوس summary در پابرگ",
      !!footerSummaryFocus && footerSummaryFocusResult.color === "rgb(143, 214, 212)" && footerSummaryFocusResult.ratio >= 3,
      footerSummaryFocusResult.ratio.toFixed(2) + ":1");
    const tableFocusContrast = (table, fixture) => {
      if (!table || !fixture) return { color: "", ratio: 0 };
      table.focus({ preventScroll: true });
      const color = getComputedStyle(table).outlineColor;
      table.blur();
      return { color, ratio: contrast210(color, getComputedStyle(fixture).backgroundColor) };
    };
    const darkTableFocusResult = tableFocusContrast(el("dark-table-focus-fixture"), darkContrastFixture);
    const footerTableFocusResult = tableFocusContrast(el("footer-table-focus-fixture"), footerContrastFixture);
    record("کنتراست حلقه فوکوس ظرف جدول در سطح تیره",
      darkTableFocusResult.color === "rgb(143, 214, 212)" && darkTableFocusResult.ratio >= 3,
      darkTableFocusResult.ratio.toFixed(2) + ":1");
    record("کنتراست حلقه فوکوس ظرف جدول در پابرگ",
      footerTableFocusResult.color === "rgb(143, 214, 212)" && footerTableFocusResult.ratio >= 3,
      footerTableFocusResult.ratio.toFixed(2) + ":1");
    const validFieldFocusContrast = (prefix, fixture) => {
      const ids = ["input", "select", "textarea"].map((type) => el(prefix + "-valid-" + type + "-focus-fixture"));
      if (!fixture || ids.some((field) => !field)) return [];
      return ids.map((field) => {
        field.focus({ preventScroll: true });
        const color = getComputedStyle(field).outlineColor;
        field.blur();
        return { color, ratio: contrast210(color, getComputedStyle(fixture).backgroundColor) };
      });
    };
    const darkValidFieldFocus = validFieldFocusContrast("dark", darkContrastFixture);
    const footerValidFieldFocus = validFieldFocusContrast("footer", footerContrastFixture);
    record("کنتراست حلقه فوکوس input/select/textarea معتبر در سطح تیره",
      darkValidFieldFocus.length === 3 && darkValidFieldFocus.every((item) => item.color === "rgb(143, 214, 212)" && item.ratio >= 3),
      darkValidFieldFocus.map((item) => item.ratio.toFixed(2) + ":1").join("، "));
    record("کنتراست حلقه فوکوس input/select/textarea معتبر در پابرگ",
      footerValidFieldFocus.length === 3 && footerValidFieldFocus.every((item) => item.color === "rgb(143, 214, 212)" && item.ratio >= 3),
      footerValidFieldFocus.map((item) => item.ratio.toFixed(2) + ":1").join("، "));
    record("کنتراست AA متن کم‌رنگ روی سطح نرم",
      softFixtureRatios.length === 2 && softFixtureRatios.every((ratio) => ratio >= 4.5),
      softFixtureRatios.map((ratio) => ratio.toFixed(2) + ":1").join("، "));
    record("کنتراست AA متن کم‌رنگ روی سطح تیره",
      darkFixtureRatios.length >= 12 && darkFixtureRatios.every((ratio) => ratio >= 4.5),
      darkFixtureRatios.map((ratio) => ratio.toFixed(2) + ":1").join("، "));

    record("کنتراست AA متن کم‌رنگ در پابرگ",
      footerFixtureRatios.length >= 12 && footerFixtureRatios.every((ratio) => ratio >= 4.5),
      footerFixtureRatios.map((ratio) => ratio.toFixed(2) + ":1").join("، "));
    record("قانون روشن راهنمای فرم در سطوح تیره",
      /\.ui-section--dark\s+\.ui-field__hint,\s*\.is-dark\s+\.ui-field__hint,\s*\.site-footer\s+\.ui-field__hint\s*\{[^}]*color:\s*#d0dce5/i.test(cssText));

    record("پوشش رنگ kicker در هر سه سطح تیره",
      /\.ui-section--dark\s+\.ui-kicker,\s*\.is-dark\s+\.ui-kicker,\s*\.site-footer\s+\.ui-kicker\s*\{[^}]*color:\s*#8fd6d4/i.test(cssText));
    record("حفظ رنگ و زمینه خوانای حالت hover اقدام متنی روی سطح تیره",
      /\.ui-section--dark\s+\.ui-button--text:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover,\s*\.is-dark\s+\.ui-button--text:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover,\s*\.site-footer\s+\.ui-button--text:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover\s*\{[^}]*background:\s*var\(--theme-soft\);[^}]*color:\s*var\(--theme-primary-dark\);/i.test(cssText));

    record("پوشش رنگ اقدام متنی در هر سه سطح تیره",
      /\.ui-section--dark\s+\.ui-button--text,\s*\.is-dark\s+\.ui-button--text,\s*\.site-footer\s+\.ui-button--text\s*\{[^}]*color:\s*#8fd6d4/i.test(cssText));

    record("پوشش رنگ دکمه outline در هر سه سطح تیره",
      /\.ui-section--dark\s+\.ui-button--outline,\s*\.is-dark\s+\.ui-button--outline,\s*\.site-footer\s+\.ui-button--outline\s*\{[^}]*color:\s*#8fd6d4/i.test(cssText));

    record("مرز و حلقه فوکوس فیلد نامعتبر در سطوح تیره",
      /\.ui-section--dark\s+:where\(input, select, textarea\)\[aria-invalid="true"\],\s*\.is-dark\s+:where\(input, select, textarea\)\[aria-invalid="true"\],\s*\.site-footer\s+:where\(input, select, textarea\)\[aria-invalid="true"\]\s*\{[^}]*border-color:\s*#ffb4a9;[^}]*outline-color:\s*#ffb4a9;/s.test(cssText) &&
      /\.ui-section--dark\s+:where\(input, select, textarea\)\[aria-invalid="true"\]:focus-visible,[\s\S]*?\.site-footer\s+:where\(input, select, textarea\)\[aria-invalid="true"\]:focus-visible\s*\{[^}]*outline-color:\s*#ffb4a9;/s.test(cssText));
    record("محدود بودن hover دکمه به کنترل فعال",
      /\.ui-button:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover\s*\{[^}]*background:\s*var\(--theme-primary-dark\)/s.test(cssText) &&
      /\.ui-button--secondary:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover\s*\{[^}]*background:\s*var\(--theme-soft\)/s.test(cssText));
    record("عدم تکرار cursor و opacity در قاعده غیرفعال دکمه",
      /\.ui-button:disabled,\s*\.ui-button\[aria-disabled="true"\]\s*\{\s*transform:\s*none;\s*\}/s.test(cssText) &&
      /button\[disabled\],\s*\.ui-button\[disabled\],\s*button\[aria-disabled="true"\],\s*\.ui-button\[aria-disabled="true"\]\s*\{[^}]*cursor:\s*not-allowed;[^}]*opacity:\s*\.62;/s.test(cssText));
    const formActionFocusContrast = (id, fixture) => {
      const button = el(id);
      if (!button || !fixture) return { color: "", ratio: 0 };
      button.focus({ preventScroll: true });
      const color = getComputedStyle(button).outlineColor;
      button.blur();
      return { color, ratio: contrast210(color, getComputedStyle(fixture).backgroundColor) };
    };
    const darkFormActionFocus = formActionFocusContrast("dark-form-action-focus-fixture", darkContrastFixture);
    const footerFormActionFocus = formActionFocusContrast("footer-form-action-focus-fixture", footerContrastFixture);
    record("کنتراست واقعی حلقه فوکوس اکشن فرم در سطح تیره",
      darkFormActionFocus.color === "rgb(143, 214, 212)" && darkFormActionFocus.ratio >= 3,
      darkFormActionFocus.ratio.toFixed(2) + ":1");
    record("کنتراست واقعی حلقه فوکوس اکشن فرم در پابرگ",
      footerFormActionFocus.color === "rgb(143, 214, 212)" && footerFormActionFocus.ratio >= 3,
      footerFormActionFocus.ratio.toFixed(2) + ":1");
    const lateForcedFocusBlock = extractCssBlock(cssText.slice(cssText.lastIndexOf("@media (forced-colors: active)")), "@media (forced-colors: active)");
    record("حفظ رنگ سیستمی فوکوس در اکشن‌های فرم پس از قواعد دیرهنگام",
      /\.ui-form-actions > button:focus-visible,\s*\.ui-form-actions > \.ui-button:focus-visible,\s*\.ui-input-group__action:focus-visible\s*\{[^}]*outline:\s*3px solid Highlight;[^}]*outline-offset:\s*3px;/s.test(lateForcedFocusBlock) &&
      cssText.lastIndexOf("@media (forced-colors: active)") >
        cssText.lastIndexOf(".ui-input-group__action:focus-visible", cssText.lastIndexOf("@media (forced-colors: active)") - 1));
    record("حفظ رنگ حلقه فوکوس فرم روی سطوح تیره",
      /\.ui-section--dark \.ui-form-actions > :where\(button, \.ui-button\):focus-visible,\s*\.is-dark \.ui-form-actions > :where\(button, \.ui-button\):focus-visible,\s*\.site-footer \.ui-form-actions > :where\(button, \.ui-button\):focus-visible\s*\{\s*outline-color:\s*#8fd6d4;/s.test(cssText));
    record("محدود بودن حالت فشرده دکمه به کنترل فعال",
      /\.ui-button:active:not\(:disabled\):not\(\[aria-disabled="true"\]\)\s*\{[^}]*transform:\s*translateY\(1px\)/s.test(cssText));
    record("محدود بودن hover اقدام متنی به کنترل فعال",
      /\.ui-button--text:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover\s*\{[^}]*background:\s*var\(--theme-soft\)/s.test(cssText) &&
      /\.ui-section--dark \.ui-button--text:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover,[\s\S]*?\.site-footer \.ui-button--text:not\(:disabled\):not\(\[aria-disabled="true"\]\):hover\s*\{[^}]*color:\s*var\(--theme-primary-dark\)/s.test(cssText) &&
      !!el("dark-disabled-text-hover-fixture")?.disabled &&
      el("footer-disabled-text-hover-fixture")?.getAttribute("aria-disabled") === "true");
    record("کنتراست حلقه فوکوس دکمه و اقدام گروه ورودی در زمینه تیره",
      /\.ui-section--dark\s+\.ui-button:focus-visible,\s*\.is-dark\s+\.ui-button:focus-visible,\s*\.site-footer\s+\.ui-button:focus-visible,\s*\.ui-section--dark\s+\.ui-input-group__action:focus-visible,\s*\.is-dark\s+\.ui-input-group__action:focus-visible,\s*\.site-footer\s+\.ui-input-group__action:focus-visible\s*\{[^}]*outline-color:\s*#8fd6d4/i.test(cssText));


    // ۱۴۱: سرریز عناصر تو در تو؛ محتوای جدول فقط در ظرف خودش پیمایش می‌شود.
    const viewportOverflow = [...root.querySelectorAll("*")].filter((node) => {
      if (node.closest("[hidden], .ui-table-wrap table")) return false;
      const style = getComputedStyle(node);
      if (style.position === "fixed" || style.display === "none" || style.visibility === "hidden") return false;
      const rect = node.getBoundingClientRect();
      return rect.width > 0 && (rect.left < -1 || rect.right > window.innerWidth + 1);
    });
    record("سرریز افقی عناصر تو در تو", viewportOverflow.length === 0,
      "عنصر خارج از viewport: " + viewportOverflow.length);

    // ۱۴۲: تنوع کنترل‌های بومی و حداقل اندازه‌پذیری در زوم.
    const typedInputs = [...root.querySelectorAll("input")].map((node) => node.type);
    const requiredTypes = ["email", "text", "checkbox", "number"];
    const missingTypes = requiredTypes.filter((type) => !typedInputs.includes(type));
    const controlsFit = [...root.querySelectorAll("input, select, textarea")].every((node) =>
      node.getBoundingClientRect().width <= node.parentElement.getBoundingClientRect().width + 1);
    record("پوشش انواع ورودی و عرض کنترل‌ها", missingTypes.length === 0 && controlsFit,
      missingTypes.length ? "نوع‌های غایب: " + missingTypes.join("، ") : "همه نوع‌های نمونه حاضرند");
    const flexibleCards = [...root.querySelectorAll(".ui-card, .product-card, .site-header__inner, .site-footer")];
    record("اندازه منطقی کارت‌ها و پوسته‌های اصلی", flexibleCards.length > 0 &&
      flexibleCards.every((node) => getComputedStyle(node).minInlineSize === "0px"));

    record("آمادگی کنترل‌ها برای بزرگ‌نمایی", [...root.querySelectorAll("input, select, textarea")].every((node) => {
      const style = getComputedStyle(node);
      return style.minInlineSize === "0px" && style.maxInlineSize !== "none";
    }), "min-inline-size: 0 و max-inline-size محدود؛ زوم واقعی ۲۰۰٪ باید دستی بررسی شود");

    // ۱۴۳: رابطه label و مقصدهای ARIA باید یکتا و قابل resolve باشند.
    const invalidAriaControls = [...root.querySelectorAll("[aria-controls]")]
      .filter((node) => !node.closest("[data-test-fixture-invalid]"))
      .filter((node) => !hasValidIdRefs(node.getAttribute("aria-controls")));
    const unlabeledInputs = [...root.querySelectorAll("input, select, textarea")]
      .filter((node) => !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"))
      .filter((node) => !node.labels?.length && !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby"));
    record("ارتباط صحیح کنترل‌ها با مقصد ARIA", invalidAriaControls.length === 0,
      "رابطه نامعتبر: " + invalidAriaControls.length);
    record("برچسب‌گذاری فرم‌ها", unlabeledInputs.length === 0,
      "کنترل بی‌برچسب: " + unlabeledInputs.length);

    // ۱۴۴: ترتیب Tab بر اساس ترتیب DOM و کنترل‌های قابل مشاهده.
    const tabStops = [...root.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')]
      .filter((node) => node.getClientRects().length && getComputedStyle(node).visibility !== "hidden");
    const positiveTabindex = tabStops.filter((node) => Number(node.getAttribute("tabindex")) > 0);
    record("ترتیب طبیعی فوکوس صفحه‌کلید", positiveTabindex.length === 0 && tabStops.length > 0,
      "tabindex مثبت: " + positiveTabindex.length);

    // ۱۴۵: لینک‌های پنجره جدید باید جداسازی opener داشته باشند.
    const unsafeExternal = [...root.querySelectorAll('a[target="_blank"]')].filter((node) => {
      const rel = (node.getAttribute("rel") || "").toLowerCase().split(/\s+/);
      return !rel.includes("noopener") || !rel.includes("noreferrer");
    });
    record("امنیت لینک‌های target blank", unsafeExternal.length === 0,
      "لینک ناایمن: " + unsafeExternal.length);

    // ۱۴۶: ابعاد ذاتی تصویر و نسبت رسانه برای جلوگیری از جابه‌جایی چیدمان.
    const mediaImages = [...root.querySelectorAll("img")];
    const unstableImages = mediaImages.filter((node) =>
      !(node.hasAttribute("width") && node.hasAttribute("height")) &&
      !node.closest("[style*='aspect-ratio'], .ui-media, [class*='__media']"));
    record("رزرو فضای تصویر برای کاهش CLS", unstableImages.length === 0,
      "تصویر بدون ابعاد/نسبت: " + unstableImages.length);

    // ۱۴۷: پشتیبانی امن از safe-area و چیدمان افقی موبایل.
    const safeAreaRule = [...document.styleSheets].some((sheet) => {
      try { return [...sheet.cssRules].some((rule) => rule.cssText.includes("safe-area-inset")); }
      catch { return false; }
    });
    record("وجود قواعد safe-area", safeAreaRule);
    const viewportFitMeta = document.querySelector('meta[name="viewport"]');
    const viewportFitPattern = /(?:^|,\s*)viewport-fit=cover(?:\s*,|$)/;
    const viewportFitCover = viewportFitPattern.test(viewportFitMeta?.content || "") &&
      viewportFitPattern.test("width=device-width, initial-scale=1, viewport-fit=cover");
    record("فعال‌سازی viewport-fit برای safe-area", viewportFitCover);
    record("تشخیص جهت نمایشگر", ["portrait", "landscape"].includes(screen.orientation?.type?.split("-")[0] || (innerWidth >= innerHeight ? "landscape" : "portrait")));

    // ۱۴۸: هسته نباید به wrapper اختصاصی site-root وابسته باشد.
    const cssSource = cssText;
    record("عدم وابستگی CSS به wrapper اجباری", !cssSource.includes(".site-root"));
    record("استفاده هدفمند از :where گروهی", cssSource.includes(":where(a, button, input, select, textarea, summary):focus-visible"));
    record("نبود :where برای عنصر ساده یا body",
      !/(?:^|,)\s*:where\(\s*(?:body|a|button)\s*\)\s*(?:,|\{)/.test(cssSource));
    record("نبود selector خالی در CSS مادر", !/^\s*\{\s*$/m.test(cssSource));
    record("باقی‌ماندن قواعد عمومی مستقیم", cssSource.includes("a {") && cssSource.includes("button {") && cssSource.includes("img {"));
    record("استفاده از کلاس‌های عمومی مستقل", cssSource.includes(".ui-button") && cssSource.includes(".ui-input"));

    // ۱۴۹: بدون JS ناوبری باید visible بماند؛ اسکریپت‌ها deferred بارگذاری شوند.
    const scripts = [...document.querySelectorAll('script[src]')];
    const deferredScripts = scripts.length > 0 &&
      scripts.every((node) => node.defer || node.async) &&
      !!document.querySelector('script[src="../js/mother.js"][defer]') &&
      !!document.querySelector('script[src="mother-browser-test.js"][defer]');
    const navProgressive = cssText.includes(".site-nav[data-ui-menu-panel]") &&
      cssText.includes('.site-nav[data-ui-menu-panel][data-ui-menu-ready="true"]');
    const landscapeNavFallback = cssText.includes("max-height: min(70vh, 520px)") &&
      cssText.includes("max-height: min(70svh, 520px)");
    record("جایگزین ارتفاع منوی موبایل در مرورگرهای قدیمی", landscapeNavFallback);
    record("بارگذاری غیرمسدودکننده اسکریپت‌ها", deferredScripts);
    record("پایه progressive enhancement ناوبری", navProgressive,
      "پنهان‌سازی موبایل باید فقط پس از فعال‌شدن JS اعمال شود");


    // ۱۵۱: دکمه‌های داخل فرم باید type صریح داشته باشند تا submit ناخواسته رخ ندهد.
    const implicitSubmitButtons = [...root.querySelectorAll("form button:not([type])")];
    record("تعیین صریح نوع دکمه‌های فرم", implicitSubmitButtons.length === 0,
      "دکمه بدون type: " + implicitSubmitButtons.length);

    // ۱۵۲: تصویرهای محتوایی باید alt داشته باشند و SVG تزئینی از فناوری کمکی پنهان باشد.
    const imagesWithoutAlt = [...root.querySelectorAll("img:not([alt])")];
    const decorativeSvgs = [...root.querySelectorAll("svg[aria-hidden='true']")];
    record("وجود ویژگی alt برای تمام تصاویر", imagesWithoutAlt.length === 0,
      "تصویر بدون alt: " + imagesWithoutAlt.length);
    record("نشانه‌گذاری SVG تزئینی", [...decorativeSvgs].every((node) => !node.hasAttribute("focusable") || node.getAttribute("focusable") === "false"));

    // ۱۵۳: محتوای aria-hidden نباید عنصر قابل فوکوس فعال در خود داشته باشد.
    const hiddenFocusable = [...root.querySelectorAll('[aria-hidden="true"] a[href], [aria-hidden="true"] button, [aria-hidden="true"] input, [aria-hidden="true"] select, [aria-hidden="true"] textarea, [aria-hidden="true"] [tabindex]:not([tabindex="-1"])')]
      .filter((node) => !node.disabled && node.getClientRects().length);
    record("نبود کنترل فوکوس‌پذیر در aria-hidden", hiddenFocusable.length === 0,
      "کنترل پنهان اما فوکوس‌پذیر: " + hiddenFocusable.length);

    // ۱۵۴: landmarkهای نام‌دار و بدون تکرار در هر ریشه.
    const namedLandmarks = [...root.querySelectorAll("nav, aside, section[aria-label], section[aria-labelledby]")];
    const unnamedLandmarks = namedLandmarks
      .filter((node) => !node.closest("[hidden], [aria-hidden='true'], [data-test-fixture-invalid]"))
      .filter((node) => !node.getAttribute("aria-label") && !node.getAttribute("aria-labelledby"));
    record("نام‌گذاری landmarkهای نیازمند نام", unnamedLandmarks.length === 0,
      "landmark بی‌نام: " + unnamedLandmarks.length);

    // ۱۵۵: مقصدهای aria-labelledby باید وجود داشته و شناسه یکتا داشته باشند.
    const brokenLabelRefs = [...root.querySelectorAll("[aria-labelledby]")]
      .filter((node) => !node.closest("[data-test-fixture-invalid]"))
      .filter((node) => !hasValidIdRefs(node.getAttribute("aria-labelledby")));
    record("اعتبار ارجاع aria-labelledby", brokenLabelRefs.length === 0,
      "ارجاع نامعتبر: " + brokenLabelRefs.length);

    // ۱۵۶: پیوندهای عملیاتی نباید مقصد خالی یا placeholder داشته باشند.
    const placeholderLinks = [...root.querySelectorAll("a")].filter((node) =>
      !node.hasAttribute("href") || ["", "#", "javascript:void(0)"].includes(node.getAttribute("href").trim().toLowerCase()));
    record("نبود پیوند بدون مقصد واقعی", placeholderLinks.length === 0,
      "پیوند placeholder: " + placeholderLinks.length);

    // ۱۵۷: stylesheet باید نسخه چاپی قابل خواندن داشته باشد.
    const printRuleExists = [...document.styleSheets].some((sheet) => {
      try { return [...sheet.cssRules].some((rule) =>
        rule.conditionText?.includes("print") || rule.cssText.startsWith("@media print")); }
      catch { return false; }
    });
    record("وجود حالت چاپ", printRuleExists);

    // ۱۵۸: حلقه فوکوس باید در حالت عادی و کنتراست اجباری قابل مشاهده بماند.
    const focusRuleExists = cssText.includes(":focus-visible");
    record("وجود نشانگر فوکوس قابل مشاهده", focusRuleExists);
    const focusUsesPrimary = /:focus-visible[^{]*\{[^}]*outline:[^;}]*var\(--theme-primary\)/s.test(cssText);
    record("استفاده از رنگ اصلی پرکنتراست برای فوکوس", focusUsesPrimary);
    const focusAccentOnly = /:focus-visible[^{]*\{[^}]*outline:[^;}]*var\(--theme-accent\)/s.test(cssText);
    record("پرهیز از accent کم‌کنتراست برای حلقه فوکوس", !focusAccentOnly);
    function extractCssBlock(source, header) {
      const start = source.indexOf(header);
      if (start < 0) return "";
      const open = source.indexOf("{", start + header.length);
      if (open < 0) return "";
      let depth = 0;
      let quote = "";
      let comment = false;
      for (let i = open; i < source.length; i += 1) {
        const char = source[i];
        const next = source[i + 1];
        if (comment) {
          if (char === "*" && next === "/") { comment = false; i += 1; }
          continue;
        }
        if (quote) {
          if (char === "\\") { i += 1; continue; }
          if (char === quote) quote = "";
          continue;
        }
        if (char === "/" && next === "*") { comment = true; i += 1; continue; }
        if (char === "\"" || char === "'") { quote = char; continue; }
        if (char === "{") depth += 1;
        if (char === "}") {
          depth -= 1;
          if (depth === 0) return source.slice(start, i + 1);
        }
      }
      return "";
    }
    const extractionFixture = '@media (outer: yes) { /* } */ .a { content: "}"; } @media (inner: yes) { .b { color: red; } } } @media (after: yes) { .c { color: blue; } }';
    const extractedFixture = extractCssBlock(extractionFixture, "@media (outer: yes)");
    record("استخراج media query با آکولادهای تو در تو", extractedFixture.includes("@media (inner: yes)") && !extractedFixture.includes("@media (after: yes)"));
    record("نادیده‌گرفتن آکولاد داخل comment و string", extractedFixture.includes('content: "}";') && extractedFixture.length > 0);
    record("رد بلوک CSS ناقص", extractCssBlock("@media (broken) { .x { color: red; }", "@media (broken)") === "");
    const forcedColorsBlock = extractCssBlock(cssText, "@media (forced-colors: active)");
    record("وجود پشتیبانی forced-colors", forcedColorsBlock.length > 0);
    record("رنگ سیستمی فوکوس در بلوک forced-colors", /:where\(a,\s*button,\s*input,\s*select,\s*textarea,\s*summary\):focus-visible\s*\{[^}]*outline:\s*3px solid Highlight/s.test(forcedColorsBlock));
    record("رنگ سیستمی فوکوس ظرف جدول", /\.ui-table-wrap:focus-visible\s*\{[^}]*outline:\s*3px solid Highlight/s.test(forcedColorsBlock));
    record("رنگ سیستمی فیلدها در بلوک forced-colors", /input,\s*select,\s*textarea\s*\{[^}]*color:\s*FieldText/s.test(forcedColorsBlock) &&
      /input,\s*select,\s*textarea\s*\{[^}]*background:\s*Field/s.test(forcedColorsBlock));
    record("رنگ و زیرخط لینک در بلوک forced-colors", /a\[href\]\s*\{[^}]*color:\s*LinkText/s.test(forcedColorsBlock) &&
      /a\[href\]\s*\{[^}]*text-decoration:\s*underline/s.test(forcedColorsBlock));
    const semanticCardSelectors = ["ui-card", "ui-panel", "product-card", "brand-grade", "customer-grade", "stat-card", "country-grade", "award-grade"];
    const forcedCardRule = /\.ui-card,\s*\.ui-panel,\s*\.product-card,\s*\.brand-grade,\s*\.customer-grade,\s*\.stat-card,\s*\.country-grade,\s*\.award-grade\s*\{[^}]*background:\s*Canvas/s.test(forcedColorsBlock) &&
      /\.ui-card,\s*\.ui-panel,\s*\.product-card,\s*\.brand-grade,\s*\.customer-grade,\s*\.stat-card,\s*\.country-grade,\s*\.award-grade\s*\{[^}]*color:\s*CanvasText/s.test(forcedColorsBlock) &&
      /\.ui-card,\s*\.ui-panel,\s*\.product-card,\s*\.brand-grade,\s*\.customer-grade,\s*\.stat-card,\s*\.country-grade,\s*\.award-grade\s*\{[^}]*box-shadow:\s*none/s.test(forcedColorsBlock) &&
      /\.ui-card,\s*\.ui-panel,\s*\.product-card,\s*\.brand-grade,\s*\.customer-grade,\s*\.stat-card,\s*\.country-grade,\s*\.award-grade\s*\{[^}]*border:\s*1px solid CanvasText/s.test(forcedColorsBlock);
    record("پوشش همه کارت‌های معنایی در forced-colors", forcedCardRule && semanticCardSelectors.every((selector) => forcedColorsBlock.includes("." + selector)));
    const prefersContrastBlock = extractCssBlock(cssText, "@media (prefers-contrast: more)");
    record("وجود پشتیبانی prefers-contrast", prefersContrastBlock.length > 0);
    record("زیرخط لینک در selector صحیح prefers-contrast", /a\[href\]\s*\{[^}]*text-decoration:\s*underline/s.test(prefersContrastBlock));
    const contrastCardRule = /\.ui-card,\s*\.ui-panel,\s*\.product-card,\s*\.brand-grade,\s*\.customer-grade,\s*\.stat-card,\s*\.country-grade,\s*\.award-grade,\s*\.ui-input,\s*\.ui-select,\s*\.ui-textarea\s*\{[^}]*border-width:\s*2px/s.test(prefersContrastBlock);
    record("تقویت مرز همه کارت‌های معنایی در prefers-contrast", contrastCardRule && semanticCardSelectors.every((selector) => prefersContrastBlock.includes("." + selector)));
    const checkLabel = el("check-touch-target")?.closest("label");
    const radioLabel = el("radio-touch-target")?.closest("label");
    record("وجود برچسب native برای checkbox و radio", !!checkLabel && !!radioLabel);
    record("حداقل اندازه منطقی برچسب‌های انتخاب", !!checkLabel && !!radioLabel &&
      getComputedStyle(checkLabel).minInlineSize === "0px" &&
      getComputedStyle(radioLabel).minInlineSize === "0px");
    record("هدف لمسی حداقل ۴۴ پیکسلی برچسب انتخاب", /\.ui-check-list\s*>\s*label\s*\{[\s\S]*?min-block-size:\s*44px/.test(cssText));
    const checkLabelHeight = checkLabel?.getBoundingClientRect().height || 0;
    const radioLabelHeight = radioLabel?.getBoundingClientRect().height || 0;
    record("ارتفاع واقعی هدف لمسی checkbox", checkLabelHeight >= 44,
      "ارتفاع: " + checkLabelHeight.toFixed(1) + "px");
    record("ارتفاع واقعی هدف لمسی radio", radioLabelHeight >= 44,
      "ارتفاع: " + radioLabelHeight.toFixed(1) + "px");
    record("ابعاد کنترل checkbox", el("check-touch-target")?.getBoundingClientRect().width >= 20 &&
      el("check-touch-target")?.getBoundingClientRect().height >= 20);
    record("ابعاد کنترل radio", el("radio-touch-target")?.getBoundingClientRect().width >= 20 &&
      el("radio-touch-target")?.getBoundingClientRect().height >= 20);
    record("نمایش فوکوس در برچسب انتخاب", /\.ui-check-list\s*>\s*label:focus-within\s*\{[\s\S]*?outline:\s*2px solid var\(--theme-primary\)/.test(cssText));
    record("شناسه یکتای کنترل‌های انتخاب fixture", !!checkLabel && !!radioLabel && checkLabel.htmlFor === "check-touch-target" && radioLabel.htmlFor === "radio-touch-target");
    const invalidEmail = el("invalid-email-fixture");
    const invalidMessage = el("invalid-email-error");
    const readonlyMessage = document.querySelector('#responsive-form textarea[readonly]');
    record("اتصال پیام خطا به فیلد نامعتبر", !!invalidEmail && invalidEmail.getAttribute("aria-invalid") === "true" && invalidEmail.getAttribute("aria-describedby") === "invalid-email-error" && !!invalidMessage);
    record("وجود قرارداد CSS برای فیلد نامعتبر", /\[aria-invalid="true"\]\s*\{[\s\S]*?border:\s*2px solid var\(--theme-danger/.test(cssText));
    record("حلقه فوکوس متمایز برای فیلد نامعتبر", /\[aria-invalid="true"\]:focus-visible\s*\{[\s\S]*?outline:\s*3px solid var\(--theme-danger/.test(cssText));
    record("حفظ خوانایی حالت فقط خواندنی", !!readonlyMessage && /:where\(input, select, textarea\)\[readonly\]/.test(cssText));
    record("گروه‌بندی کنترل‌های نامعتبر بدون تکرار selector", /:where\(input, select, textarea\)\[aria-invalid="true"\]/.test(cssText));
    record("پیام خطای فرم در fixture دارای متن است", !!invalidMessage && invalidMessage.textContent.trim().length > 0);
    const forcedColorsRule = cssText.includes("forced-colors");
    record("پشتیبانی CSS از forced-colors", forcedColorsRule);

    // ۱۵۹: رفتار منوی موبایل landscape باید سقف ارتفاع و پیمایش داخلی داشته باشد.
    const landscapeNavRule = cssText.includes("orientation: landscape") &&
      cssText.includes("max-height") && cssText.includes("overscroll-behavior");
    record("کنترل ارتفاع منوی موبایل افقی", landscapeNavRule);

    // ۱۵۰: جمع‌بندی ایستا؛ این آزمون جایگزین زوم/صفحه‌خوان و دستگاه واقعی نیست.
    const mainContent = el("main-content");
    const isVisibleIdNode = (node) => {
      if (!mainContent || !mainContent.contains(node)) return false;
      for (let current = node; current; current = current.parentElement) {
        if (current.hidden || getComputedStyle(current).display === "none") return false;
        if (current === document.documentElement) break;
      }
      const visibility = getComputedStyle(node).visibility;
      return visibility !== "hidden" && visibility !== "collapse";
    };
    const visibleIdNodes = mainContent
      ? [...(mainContent.matches("[id]") ? [mainContent] : []), ...mainContent.querySelectorAll("[id]")]
          .filter(isVisibleIdNode)
      : [];
    const visibleIds = visibleIdNodes.map((node) => node.id);
    const duplicateIds = visibleIds.filter((id, index, list) => list.indexOf(id) !== index);
    record("یکتایی شناسه‌های محتوای قابل مشاهده", !!mainContent && duplicateIds.length === 0,
      "شناسه تکراری در محتوای اصلی قابل مشاهده: " + duplicateIds.length);
    const invalidIdNodes = visibleIdNodes.filter((node) => !node.id || /\s/.test(node.id));
    record("رد شناسه‌های خالی یا دارای whitespace", invalidIdNodes.length === 3 &&
      invalidIdNodes.some((node) => node.id === "") &&
      invalidIdNodes.some((node) => node.id === "invalid id") &&
      invalidIdNodes.some((node) => node.id.includes("\t")),
      "شناسه نامعتبر: " + invalidIdNodes.length);
    record("احتساب شناسه خود ریشه main-content در ممیزی",
      !!mainContent && mainContent.id === "main-content" &&
      visibleIdNodes.some((node) => node === mainContent) &&
      visibleIds.filter((id) => id === "main-content").length === 1);
    const hiddenIdFixture = el("visibility-hidden-id-fixture");
    record("نادیده‌گرفتن شناسه‌های visibility:hidden در ممیزی بصری",
      !!hiddenIdFixture && getComputedStyle(hiddenIdFixture).visibility === "hidden" &&
      !visibleIds.includes("visibility-hidden-id-fixture"));
    const displayContentsIdFixture = el("display-contents-id-fixture");
    record("شمارش شناسه عناصر display:contents در ممیزی",
      !!displayContentsIdFixture && getComputedStyle(displayContentsIdFixture).display === "contents" &&
      visibleIds.includes("display-contents-id-fixture"));
    const visibilityOverrideParent = el("visibility-override-parent-fixture");
    const visibilityOverrideChild = el("visibility-override-child-fixture");
    record("حفظ فرزند قابل مشاهده در والد visibility:hidden",
      !!visibilityOverrideParent && !!visibilityOverrideChild &&
      getComputedStyle(visibilityOverrideParent).visibility === "hidden" &&
      getComputedStyle(visibilityOverrideChild).visibility === "visible" &&
      !visibleIds.includes("visibility-override-parent-fixture") &&
      visibleIds.includes("visibility-override-child-fixture"));
    const visibilityNestedParent = el("visibility-nested-parent-fixture");
    const visibilityNestedChild = el("visibility-nested-child-fixture");
    const visibilityNestedGrandchild = el("visibility-nested-grandchild-fixture");
    record("ممیزی visibility در چند سطح تو‌در‌تو",
      !!visibilityNestedParent && !!visibilityNestedChild && !!visibilityNestedGrandchild &&
      getComputedStyle(visibilityNestedParent).visibility === "hidden" &&
      getComputedStyle(visibilityNestedChild).visibility === "visible" &&
      getComputedStyle(visibilityNestedGrandchild).visibility === "visible" &&
      !visibleIds.includes("visibility-nested-parent-fixture") &&
      visibleIds.includes("visibility-nested-child-fixture") &&
      visibleIds.includes("visibility-nested-grandchild-fixture"));


    // ۱۶۱: viewport باید responsive باشد و بزرگ‌نمایی کاربر را محدود نکند.
    const viewportMeta = document.querySelector('meta[name="viewport"]');
    const viewportContent = viewportMeta?.content || "";
    const zoomLocked = /user-scalable\s*=\s*no|maximum-scale\s*=\s*[0-4](?:\D|$)/i.test(viewportContent);
    record("تنظیم viewport بدون قفل بزرگ‌نمایی", !!viewportMeta && /width\s*=\s*device-width/i.test(viewportContent) && !zoomLocked,
      viewportContent || "meta viewport موجود نیست");

    // ۱۶۲: زبان و جهت سند باید برای فناوری کمکی و متن چندزبانه مشخص باشند.
    const htmlLang = (document.documentElement.getAttribute("lang") || "").trim();
    const htmlDir = document.documentElement.getAttribute("dir");
    record("زبان و جهت صریح سند", !!htmlLang && ["rtl", "ltr", "auto"].includes(htmlDir),
      "lang=" + htmlLang + "، dir=" + htmlDir);

    // ۱۶۳: ترتیب تیترها نباید سطح معنایی را ناگهان رد کند.
    const headingLevels = [...root.querySelectorAll("h1,h2,h3,h4,h5,h6")].map((node) => Number(node.tagName.slice(1)));
    const headingJumps = headingLevels.slice(1).filter((level, index) => level > headingLevels[index] + 1);
    record("پیوستگی سلسله‌مراتب تیترها", headingLevels.length > 0 && headingLevels[0] === 1 && headingJumps.length === 0,
      "پرش سطح: " + headingJumps.length);

    // ۱۶۴: دکمه‌های قابل مشاهده باید نام متنی یا نام ARIA داشته باشند.
    const unnamedButtons = [...root.querySelectorAll("button")].filter((node) =>
      node.getClientRects().length && !node.disabled &&
      !(node.getAttribute("aria-label") || node.getAttribute("aria-labelledby") || node.textContent.trim()));
    record("نام قابل دسترس دکمه‌ها", unnamedButtons.length === 0, "دکمه بی‌نام: " + unnamedButtons.length);

    // ۱۶۵: محدودیت بزرگ‌نمایی در متای viewport نباید اعمال شده باشد.
    record("عدم محدودسازی زوم در موبایل", !zoomLocked,
      zoomLocked ? viewportContent : "بزرگ‌نمایی کاربر مسدود نشده است");

    // ۱۶۶: کنترل‌های متنی داخل فرم باید عرض ذاتی قابل جمع‌شدن داشته باشند.
    const constrainedControls = [...root.querySelectorAll("input,select,textarea")].every((node) => {
      const style = getComputedStyle(node);
      return style.minInlineSize === "0px" && style.maxInlineSize !== "none";
    });
    record("عرض منطقی انعطاف‌پذیر کنترل‌های فرم", constrainedControls,
      "min-inline-size:0 و max-inline-size محدود به والد");

    // ۱۶۷: تصویرهای محتوایی باید ابعاد رزروشده داشته باشند.
    const imageDimensionsMissing = [...root.querySelectorAll("img")].filter((node) =>
      !(Number(node.getAttribute("width")) > 0 && Number(node.getAttribute("height")) > 0) &&
      !node.closest("[style*='aspect-ratio'], .ui-media, [class*='__media']"));
    record("رزرو ابعاد ذاتی همه تصاویر", imageDimensionsMissing.length === 0,
      "تصویر بدون ابعاد: " + imageDimensionsMissing.length);

    // ۱۶۸: ویژگی‌های بارگذاری تنبل باید معتبر باشند.
    const lazyImages = [...root.querySelectorAll('img[loading="lazy"]')];
    const invalidLazyImages = lazyImages.filter((node) =>
      !["async", "sync", "auto"].includes(node.getAttribute("decoding") || "auto"));
    record("ویژگی‌های بارگذاری تصویر تنبل", invalidLazyImages.length === 0,
      "تصویر lazy با decoding نامعتبر: " + invalidLazyImages.length);

    // ۱۶۹: قواعد پایه رسانه باید از والد تجاوز تصویر و ویدئو جلوگیری کنند.
    const mediaWidthRule = cssText.includes("max-width: 100%") &&
      (cssText.includes("img") || cssText.includes("video"));
    record("محدودیت عرض رسانه در CSS", mediaWidthRule);

    // ۱۷۰: کنترل‌های فرم باید از ویژگی‌های منطقی برای نوشتار RTL/LTR پشتیبانی کنند.
    const logicalControlRule = cssText.includes("min-inline-size") || cssText.includes("max-inline-size") ||
      cssText.includes("padding-inline") || cssText.includes("margin-inline");
    record("استفاده از ویژگی‌های منطقی چیدمان", logicalControlRule);


    // ۱۷۱: کاهش حرکت سیستم باید در CSS مادر پشتیبانی شود.
    record("پشتیبانی از prefers-reduced-motion", /prefers-reduced-motion\s*:\s*reduce/.test(cssText));
    record("ادغام قواعد کاهش حرکت در یک بلوک", (cssText.match(/@media\s*\(prefers-reduced-motion:\s*reduce\)/g) || []).length === 1);
    record("یکپارچگی بلوک hover دستگاه اشاره‌گر", (cssText.match(/@media\s*\(hover:\s*hover\)\s*and\s*\(pointer:\s*fine\)/g) || []).length === 1);
    record("اولویت reduced-motion بر hover", cssText.lastIndexOf("@media (prefers-reduced-motion: reduce)") > cssText.lastIndexOf("@media (hover: hover) and (pointer: fine)"));
    record("عدم تکرار selector پایه اندازه فرم", (cssText.match(/input, select, textarea\s*\{[^}]*min-inline-size:\s*0[^}]*max-inline-size:\s*100%/g) || []).length === 1);

    // ۱۷۲: در حالت کاهش حرکت، transition و animation باید به حداقل برسند.
    record("کاهش حرکت‌های غیرضروری", /prefers-reduced-motion\s*:\s*reduce[\s\S]*?(animation-duration|transition-duration)/.test(cssText));

    // ۱۷۳: مدل جعبه‌ای باید قابل پیش‌بینی و شامل padding/border باشد.
    record("مدل box-sizing سراسری", /box-sizing\s*:\s*border-box/.test(cssText));

    // ۱۷۴: محتوای متنی بلند باید امکان شکستن امن داشته باشد.
    record("شکستن امن متن بلند", /overflow-wrap\s*:\s*anywhere/.test(cssText) || /overflow-wrap\s*:\s*break-word/.test(cssText));

    // ۱۷۵: کنترل‌های لمسی پایه باید ارتفاع هدف مناسبی داشته باشند.
    record("حداقل ارتفاع کنترل‌های لمسی", /min-height\s*:\s*44px/.test(cssText) || /min-block-size\s*:\s*44px/.test(cssText));

    // ۱۷۶: عناصر ورودی نباید با تغییر فونت مرورگر از ظرف بیرون بزنند.
    record("اندازه‌گیری منعطف ورودی‌ها", /max-inline-size\s*:\s*100%/.test(cssText) && /min-inline-size\s*:\s*0/.test(cssText));

    // ۱۷۷: focus-visible باید بدون وابستگی به hover در CSS تعریف شده باشد.
    record("نمایش فوکوس مستقل از hover", /:focus-visible/.test(cssText));

    // ۱۷۸: تصاویر و ویدئوها باید در ظرف خود نسبت ابعاد را حفظ کنند.
    record("حفظ نسبت ابعاد رسانه", /block-size\s*:\s*auto/.test(cssText) && /max-inline-size\s*:\s*100%/.test(cssText));

    // ۱۷۹: محتوای جدول عریض باید ظرف پیمایش داشته باشد، نه سرریز کل صفحه.
    record("اندازه منطقی ظرف پیمایش جدول", !!tableWrap &&
      getComputedStyle(tableWrap).minInlineSize === "0px" &&
      getComputedStyle(tableWrap).maxInlineSize === "100%");
    record("ظرف مستقل پیمایش جدول", !!tableWrap && getComputedStyle(tableWrap).overflowX === "auto");
    record("پیمایش افقی واقعی جدول", !!tableWrap && tableWrap.scrollWidth > tableWrap.clientWidth,
      "عرض محتوا: " + (tableWrap?.scrollWidth || 0) + "؛ عرض ظرف: " + (tableWrap?.clientWidth || 0));
    record("دسترسی صفحه‌کلید به ظرف جدول", !!tableWrap && tableWrap.tabIndex >= 0);
    record("نام و نقش قابل دسترس ظرف جدول", !!tableWrap && tableWrap.getAttribute("role") === "region" &&
      !!tableWrap.getAttribute("aria-label")?.trim());

    // ۱۸۰: اندازه‌گیری fixture باید با تغییر اندازه پنجره دوباره اجرا شود.
    record("وجود پایش تغییر viewport", typeof checkResponsive === "function");

    checkResponsive();
    record("همگامی وضعیت کلی با شکست‌های responsive",
      summary.getAttribute("data-test-status") ===
      (failed || Number(summary.getAttribute("data-responsive-failed")) ? "failed" : "passed"));
    record("گزارش responsive دارای ۱۵ معیار مستقل",
      summary.getAttribute("data-responsive-count") === "15" &&
      Number(summary.getAttribute("data-responsive-passed")) +
      Number(summary.getAttribute("data-responsive-failed")) === 15);
    window.dispatchEvent(new Event("resize"));
    record("به‌روزرسانی گزارش پس از resize",
      summary.getAttribute("data-viewport-width") === String(window.innerWidth));
    record("گزارش تشخیصی گرید عمومی",
      summary.getAttribute("data-reusable-ui-grid-status") === "passed" &&
      Number(summary.getAttribute("data-reusable-ui-grid-columns")) >= 1);

    // ۱۶۰: شمارش نتایج پس از تمام assertionهای نهایی انجام می‌شود.
    const resultItems = [...results.querySelectorAll("[data-test-status]")];
    const statusConsistent = resultItems.length === passed + failed &&
      resultItems.every((item) => ["passed", "failed"].includes(item.dataset.testStatus));
    record("سازگاری گزارش نهایی آزمون", statusConsistent,
      "تعداد نتایج: " + resultItems.length);

    // خلاصه نهایی باید شکست همین assertionهای پایانی را نیز منعکس کند.
    checkResponsive();
    summary.setAttribute("data-test-complete", "true");
  };

  run().catch((error) => {
    summary.textContent = "اجرای آزمون متوقف شد: " + error.message;
    summary.setAttribute("data-test-status", "error");
    summary.setAttribute("data-test-complete", "true");
  });
})();