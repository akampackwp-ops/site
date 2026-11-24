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
