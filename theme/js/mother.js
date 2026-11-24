/* Mother JS */
(() => {
  "use strict";

  let booted = false;

  /* Scroll reveal: same bottom-to-top animation and observer as theme/4.html. */
  const startReveal = () => {
    const items = document.querySelectorAll(".reveal");
    if (!items.length) return;

    const reduceMotion = typeof window.matchMedia === "function" &&
      window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    if (reduceMotion || typeof window.IntersectionObserver !== "function") {
      items.forEach((item) => item.classList.add("visible"));
      return;
    }

    const observer = new IntersectionObserver((entries, activeObserver) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add("visible");
        activeObserver.unobserve(entry.target);
      });
    }, { threshold: 0.12 });

    items.forEach((item) => observer.observe(item));
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", startReveal, { once: true });
  } else {
    startReveal();
  }

  const boot = () => {
    if (booted) return;
    booted = true;

    const root = document.documentElement;
    root.classList.add("js");

    const media = typeof window.matchMedia === "function"
      ? window.matchMedia("(max-width: 767.98px)")
      : null;

    /* Unique ID index */
    const uniqueTargets = new Map();
    document.querySelectorAll("[id]").forEach((element) => {
      if (!element.id) return;
      uniqueTargets.set(element.id, uniqueTargets.has(element.id) ? null : element);
    });
    const getUniqueTarget = (value) => {
      if (typeof value !== "string") return null;
      const ids = value.split(/[ \t\n\f\r]+/).filter(Boolean);
      return ids.length === 1 ? uniqueTargets.get(ids[0]) || null : null;
    };
    const menus = [];
    const disclosures = [];

    /* Shared event listeners */
    if (document.querySelector(".menutoggle, [data-ui-menu-toggle], [data-ui-disclosure]")) {
      document.addEventListener("keydown", (event) => {
        if (event.key !== "Escape") return;
        const active = document.activeElement;
        let activeDisclosure = null;
        for (const disclosure of disclosures) {
          if (!disclosure.isOpen()) continue;
          if (!disclosure.button.contains(active) && !disclosure.panel.contains(active)) continue;
          if (!activeDisclosure || activeDisclosure.panel.contains(disclosure.button)) {
            activeDisclosure = disclosure;
          }
        }
        if (activeDisclosure) {
          activeDisclosure.setExpanded(false);
          activeDisclosure.button.focus();
          return;
        }
        let activeMenu = null;
        for (const menu of menus) {
          if (!menu.isOpen() || (!menu.button.contains(active) && !menu.panel.contains(active))) continue;
          if (!activeMenu || activeMenu.panel.contains(menu.button)) activeMenu = menu;
        }
        if (activeMenu) activeMenu.close(true);
      });

      document.addEventListener("click", (event) => {
        const target = event.target;
        const clickedMenuToggle = target?.closest?.(".menutoggle, [data-ui-menu-toggle]");
        menus.forEach((menu) => {
          if (menu.isOpen() && !menu.button.contains(target) &&
              !menu.panel.contains(target) && !clickedMenuToggle) menu.close();
        });
        disclosures.forEach((disclosure) => {
          const isOpen = disclosure.isOpen();
          if (isOpen && !disclosure.button.contains(target) && !disclosure.panel.contains(target)) {
            disclosure.setExpanded(false);
          }
        });
      });
    }

    const menuButtons = document.querySelectorAll(".menutoggle, [data-ui-menu-toggle]");
    menuButtons.forEach((button) => { button.hidden = true; });

    menuButtons.forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = getUniqueTarget(panelId);

      if (button.tagName !== "BUTTON" || !panel || !panel.matches("[data-ui-menu-panel], .nav")) return;

      button.hidden = false;
      let openState = false;
      const isOpen = () => openState;

      const close = (restoreFocus = false) => {
        openState = false;
        button.setAttribute("aria-expanded", "false");
        button.setAttribute("aria-label", "باز کردن منو");
        panel.hidden = media ? media.matches : false;
        if (restoreFocus) button.focus();
      };

      const open = () => {
        panel.hidden = false;
        openState = true;
        button.setAttribute("aria-expanded", "true");
        button.setAttribute("aria-label", "بستن منو");
      };

      menus.push({ button, panel, isOpen, close });

      button.addEventListener("click", () => {
        if (isOpen()) close();
        else open();
      });

      panel.addEventListener("click", (event) => {
        const target = event.target;
        const closeControl = target?.closest?.("[data-ui-menu-close]");
        const link = target?.closest?.("a");

        if (closeControl && panel.contains(closeControl)) {
          close(true);
          return;
        }

        if (link && panel.contains(link)) close();
      });

      const closeOnFocusLeave = (event) => {
        const next = event.relatedTarget;
        if (!next) {
          close();
          return;
        }
        if (button.contains(next) || panel.contains(next) || menus.some((menu) => menu.button.contains(next))) return;
        close();
      };

      button.addEventListener("focusout", closeOnFocusLeave);
      panel.addEventListener("focusout", closeOnFocusLeave);

      close();
    });

    if (media) {
      const resetMenusForViewport = (event) => {
        if (!event.matches) menus.forEach((menu) => menu.close());
      };
      if (typeof media.addEventListener === "function") {
        media.addEventListener("change", resetMenusForViewport);
      } else if (typeof media.addListener === "function") {
        media.addListener(resetMenusForViewport);
      }
    }

    /* Roll inventory planning */
    document.querySelectorAll("[data-ui-stock-planner]").forEach((planner) => {
      const fields = Object.fromEntries(
        ["usage", "lead", "safety", "current"].map((name) => [
          name,
          planner.querySelector('[data-stock-input="' + name + '"]')
        ])
      );
      const output = Object.fromEntries(
        ["coverage", "threshold", "order", "message"].map((name) => [
          name,
          planner.querySelector('[data-stock-result="' + name + '"]')
        ])
      );
      if (Object.values(fields).some((field) => !field) ||
          Object.values(output).some((element) => !element)) return;

      const parseNumber = (value) => {
        const normalized = String(value ?? "")
          .replace(/[۰-۹]/g, (digit) => String("۰۱۲۳۴۵۶۷۸۹".indexOf(digit)))
          .replace(/[٠-٩]/g, (digit) => String("٠١٢٣٤٥٦٧٨٩".indexOf(digit)))
          .replace(/[٬,]/g, "")
          .replace(/٫/g, ".");
        if (!normalized.trim()) return NaN;
        return Number(normalized);
      };
      const format = (value, maximumFractionDigits = 1) =>
        new Intl.NumberFormat("fa-IR", { maximumFractionDigits }).format(value);
      const clear = () => {
        output.coverage.textContent = "—";
        output.threshold.textContent = "—";
        output.order.textContent = "—";
      };
      const calculate = () => {
        const values = Object.fromEntries(
          Object.entries(fields).map(([name, field]) => [name, parseNumber(field.value)])
        );
        const invalid = Object.entries(values).some(([name, value]) =>
          !Number.isFinite(value) || value < 0 || (name === "usage" && value === 0)
        );
        if (invalid) {
          clear();
          output.message.textContent = "مصرف روزانه باید بیشتر از صفر باشد و سایر مقادیر باید عددی نامنفی باشند.";
          return;
        }
        const threshold = values.usage * values.lead + values.safety;
        const order = Math.max(0, Math.ceil(threshold - values.current));
        const coverage = values.current / values.usage;
        output.coverage.textContent = format(coverage, 2) + " روز";
        output.threshold.textContent = format(threshold, 2) + " رول";
        output.order.textContent = format(order, 0) + " رول";
        output.message.textContent = order > 0
          ? "موجودی فعلی از نقطه سفارش محاسبه‌شده پایین‌تر است؛ مقدار پیشنهادی، کسری تا نقطه سفارش با گردکردن به رول کامل است."
          : "موجودی فعلی به نقطه سفارش محاسبه‌شده رسیده یا از آن بیشتر است.";
      };
      Object.values(fields).forEach((field) => {
        field.addEventListener("input", calculate);
        field.addEventListener("change", calculate);
      });
      const reset = planner.querySelector("[data-stock-reset]");
      if (reset) reset.addEventListener("click", () => {
        window.setTimeout(calculate, 0);
      });
      calculate();
    });

    /* Batch traceability record */
    document.querySelectorAll("[data-ui-traceability]").forEach((root) => {
      const form = root.querySelector("[data-trace-form]");
      const result = root.querySelector("[data-trace-result]");
      const printButton = root.querySelector("[data-trace-print]");
      const status = root.querySelector("[data-trace-status]");
      if (!form || !result || !printButton || !status) return;

      const fields = [
        ["supplier", "تأمین‌کننده"],
        ["supplierLot", "شماره بچ تأمین‌کننده"],
        ["internalLot", "شناسه بچ ورودی"],
        ["family", "خانواده محصول"],
        ["specification", "مشخصات فیلم"],
        ["quantity", "تعداد رول"],
        ["receivedDate", "تاریخ دریافت"],
        ["location", "محل نگهداری"],
        ["productionLot", "شناسه بچ تولید"],
        ["productionDate", "تاریخ تولید"],
        ["line", "خط تولید"],
        ["customer", "مشتری یا مقصد"],
        ["orderNo", "شماره سفارش"],
        ["dispatchNo", "شناسه محموله خروجی"],
        ["dispatchDate", "تاریخ ارسال"],
        ["notes", "یادداشت و ارجاع مدارک"]
      ];
      let currentRecord = null;
      const getValue = (name) => {
        const field = form.elements.namedItem(name);
        return field ? String(field.value || "").trim() : "";
      };
      const createPrintDocument = (record) => {
        const printWindow = window.open("", "_blank");
        if (!printWindow) {
          status.textContent = "پنجره چاپ باز نشد؛ اجازه بازشدن پنجره جدید را در مرورگر بررسی کنید.";
          return;
        }
        const doc = printWindow.document;
        doc.open();
        doc.write("<!doctype html><html lang=\"fa\" dir=\"rtl\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>شناسنامه ردیابی بچ</title></head><body></body></html>");
        doc.close();
        let loadedStyles = 0;
        const printWhenReady = () => {
          loadedStyles += 1;
          if (loadedStyles === 2) printWindow.print();
        };
        const style = doc.createElement("link");
        style.rel = "stylesheet";
        style.href = new URL("css/mother.css", window.location.href).href;
        style.addEventListener("load", printWhenReady, { once: true });
        style.addEventListener("error", printWhenReady, { once: true });
        doc.head.appendChild(style);
        const rtl = doc.createElement("link");
        rtl.rel = "stylesheet";
        rtl.href = new URL("css/rtl.css", window.location.href).href;
        rtl.addEventListener("load", printWhenReady, { once: true });
        rtl.addEventListener("error", printWhenReady, { once: true });
        doc.head.appendChild(rtl);
        const container = doc.createElement("main");
        container.className = "container section";
        const heading = doc.createElement("h1");
        heading.textContent = "شناسنامه ردیابی بچ فیلم بسته‌بندی";
        container.appendChild(heading);
        const intro = doc.createElement("p");
        intro.textContent = "گزارش تهیه‌شده از اطلاعات ثبت‌شده در فرم؛ صحت و کامل‌بودن داده‌ها باید با اسناد واقعی تطبیق داده شود.";
        container.appendChild(intro);
        const list = doc.createElement("div");
        list.className = "grade grade2";
        record.forEach(([label, value]) => {
          if (!value) return;
          const item = doc.createElement("section");
          item.className = "card stack";
          const term = doc.createElement("strong");
          term.textContent = label;
          const description = doc.createElement("p");
          description.textContent = value;
          item.append(term, description);
          list.appendChild(item);
        });
        container.appendChild(list);
        const foot = doc.createElement("p");
        foot.textContent = "این برگه به‌تنهایی گواهی کیفیت یا تأیید انطباق محصول نیست؛ اسناد ورودی، سوابق تولید و مدارک ارسال باید جداگانه نگهداری شوند.";
        container.appendChild(foot);
        doc.body.appendChild(container);
        status.textContent = "نسخه چاپی در پنجره جداگانه آماده می‌شود.";
      };

      form.addEventListener("submit", (event) => {
        event.preventDefault();
        if (!form.reportValidity()) return;
        const record = fields.map(([name, label]) => [label, getValue(name)]);
        const generatedAt = new Intl.DateTimeFormat("fa-IR", {
          dateStyle: "medium", timeStyle: "short"
        }).format(new Date());
        record.push(["زمان تهیه برگه", generatedAt]);
        currentRecord = record;
        result.replaceChildren();
        const list = document.createElement("dl");
        list.className = "grade grade2";
        record.forEach(([label, value]) => {
          if (!value) return;
          const item = document.createElement("div");
          item.className = "card stack";
          const term = document.createElement("dt");
          term.textContent = label;
          const description = document.createElement("dd");
          description.textContent = value;
          item.append(term, description);
          list.appendChild(item);
        });
        result.appendChild(list);
        result.hidden = false;
        printButton.disabled = false;
        status.textContent = "شناسنامه از اطلاعات واردشده ساخته شد. پیش از استفاده، شناسه‌ها و مدارک مرجع را تطبیق دهید.";
      });

      form.addEventListener("reset", () => {
        currentRecord = null;
        result.replaceChildren();
        result.hidden = true;
        printButton.disabled = true;
        status.textContent = "فرم پاک شد؛ اطلاعات در این صفحه ذخیره نمی‌شوند.";
      });
      printButton.addEventListener("click", () => {
        if (currentRecord) createPrintDocument(currentRecord);
      });
    });

    /* Customer complaint and corrective action record */
    document.querySelectorAll("[data-ui-customer-case]").forEach((root) => {
      const form = root.querySelector("[data-case-form]");
      const result = root.querySelector("[data-case-result]");
      const printButton = root.querySelector("[data-case-print]");
      const status = root.querySelector("[data-case-status]");
      if (!form || !result || !printButton || !status) return;

      const fields = [
        ["caseId", "شناسه شکایت"],
        ["receivedDate", "تاریخ دریافت"],
        ["channel", "مسیر دریافت"],
        ["customer", "مشتری یا واحد گزارش‌دهنده"],
        ["contact", "راه ارتباطی یا ارجاع تماس"],
        ["product", "خانواده محصول"],
        ["specification", "مشخصات یا کد محصول"],
        ["orderNo", "شماره سفارش یا محموله"],
        ["batchNo", "شناسه بچ یا رول"],
        ["issueType", "موضوع شکایت"],
        ["description", "شرح مشاهده مشتری"],
        ["impact", "اثر یا دامنه احتمالی"],
        ["containment", "اقدام فوری و مهار اولیه"],
        ["why1", "چرا ۱"],
        ["why2", "چرا ۲"],
        ["why3", "چرا ۳"],
        ["why4", "چرا ۴"],
        ["why5", "چرا ۵"],
        ["why1", "چرا ۱"],
        ["why2", "چرا ۲"],
        ["why3", "چرا ۳"],
        ["why4", "چرا ۴"],
        ["why5", "چرا ۵"],
        ["cause", "علت ریشه‌ای یا فرضیه بررسی"],
        ["evidence", "شواهد و مدارک بررسی"],
        ["action", "اقدام اصلاحی پیشنهادی"],
        ["owner", "مسئول پیگیری"],
        ["dueDate", "موعد اقدام"],
        ["verification", "روش بررسی اثربخشی"],
        ["reviewDate", "تاریخ بازبینی اثربخشی"],
        ["outcome", "نتیجه بازبینی و وضعیت پرونده"]
      ];
      let currentRecord = null;
      const valueOf = (name) => {
        const field = form.elements.namedItem(name);
        return field ? String(field.value || "").trim() : "";
      };
      const printRecord = (record) => {
        const printWindow = window.open("", "_blank");
        if (!printWindow) {
          status.textContent = "پنجره چاپ باز نشد؛ اجازه بازشدن پنجره جدید را در مرورگر بررسی کنید.";
          return;
        }
        const doc = printWindow.document;
        doc.open();
        doc.write("<!doctype html><html lang=\\"fa\\" dir=\\"rtl\\"><head><meta charset=\\"utf-8\\"><meta name=\\"viewport\\" content=\\"width=device-width,initial-scale=1\\"><title>گزارش رسیدگی به شکایت</title></head><body></body></html>");
        doc.close();
        let loaded = 0;
        const ready = () => { loaded += 1; if (loaded === 2) printWindow.print(); };
        [["css/mother.css"], ["css/rtl.css"]].forEach(([href]) => {
          const link = doc.createElement("link");
          link.rel = "stylesheet";
          link.href = new URL(href, window.location.href).href;
          link.addEventListener("load", ready, { once: true });
          link.addEventListener("error", ready, { once: true });
          doc.head.appendChild(link);
        });
        const main = doc.createElement("main");
        main.className = "container section";
        const heading = doc.createElement("h1");
        heading.textContent = "گزارش رسیدگی به شکایت مشتری و اقدام اصلاحی";
        main.appendChild(heading);
        const intro = doc.createElement("p");
        intro.textContent = "گزارش بر اساس اطلاعات ثبت‌شده؛ تصمیم نهایی باید با شواهد و سوابق واقعی تطبیق داده شود.";
        main.appendChild(intro);
        const list = doc.createElement("div");
        list.className = "grade grade2";
        record.forEach(([label, value]) => {
          if (!value) return;
          const item = doc.createElement("section");
          item.className = "card stack";
          const term = doc.createElement("strong");
          term.textContent = label;
          const description = doc.createElement("p");
          description.textContent = value;
          item.append(term, description);
          list.appendChild(item);
        });
        main.appendChild(list);
        const note = doc.createElement("p");
        note.textContent = "این گزارش به‌تنهایی اثبات علت، پذیرش مسئولیت یا تأیید اثربخشی اقدام نیست؛ مدارک پشتیبان باید جداگانه نگهداری شوند.";
        main.appendChild(note);
        doc.body.appendChild(main);
        status.textContent = "گزارش چاپی در پنجره جداگانه آماده می‌شود.";
      };

      form.addEventListener("submit", (event) => {
        event.preventDefault();
        if (!form.reportValidity()) return;
        const record = fields.map(([name, label]) => [label, valueOf(name)]);
        record.push(["زمان تهیه گزارش", new Intl.DateTimeFormat("fa-IR", {
          dateStyle: "medium", timeStyle: "short"
        }).format(new Date())]);
        currentRecord = record;
        result.replaceChildren();
        const list = document.createElement("div");
        list.className = "grade grade2";
        record.forEach(([label, value]) => {
          if (!value) return;
          const item = document.createElement("section");
          item.className = "card stack";
          const term = document.createElement("strong");
          term.textContent = label;
          const description = document.createElement("p");
          description.textContent = value;
          item.append(term, description);
          list.appendChild(item);
        });
        result.appendChild(list);
        result.hidden = false;
        printButton.disabled = false;
        status.textContent = "گزارش ساخته شد؛ پیش از ارسال یا بستن پرونده، شواهد و مسئولیت‌ها را بازبینی کنید.";
      });
      form.addEventListener("reset", () => {
        currentRecord = null;
        result.replaceChildren();
        result.hidden = true;
        printButton.disabled = true;
        status.textContent = "فرم پاک شد؛ اطلاعات در این صفحه ذخیره نمی‌شوند.";
      });
      printButton.addEventListener("click", () => {
        if (currentRecord) printRecord(currentRecord);
      });
    });

    /* Disclosure control */
    document.querySelectorAll("[data-ui-disclosure]").forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = getUniqueTarget(panelId);
      if (button.tagName !== "BUTTON" || !panel) return;
      if (!panel.matches("[data-ui-disclosure-panel]")) return;
      let openState = false;
      const setExpanded = (expanded) => {
        openState = expanded;
        button.setAttribute("aria-expanded", String(expanded));
        panel.hidden = !expanded;
      };
      const isOpen = () => openState;
      disclosures.push({ button, panel, setExpanded, isOpen });
      setExpanded(false);
      button.addEventListener("click", () => {
        setExpanded(!isOpen());
      });
    });

    /* Password visibility */
    document.querySelectorAll("[data-ui-password-toggle]").forEach((button) => {
      const inputId = button.getAttribute("aria-controls");
      const input = getUniqueTarget(inputId);
      if (button.tagName !== "BUTTON" || !input) return;
      if (!input.matches('input[type="password"], input[type="text"]')) return;
      const initialVisible = input.type === "text";
      button.setAttribute("aria-pressed", String(initialVisible));
      button.setAttribute("aria-label", initialVisible ? "پنهان کردن رمز عبور" : "نمایش رمز عبور");
      button.addEventListener("click", () => {
        const visible = input.type === "password";
        input.type = visible ? "text" : "password";
        button.setAttribute("aria-pressed", String(visible));
        button.setAttribute("aria-label", visible ? "پنهان کردن رمز عبور" : "نمایش رمز عبور");
      });
    });



  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot, { once: true });
  } else {
    boot();
  }
})();
