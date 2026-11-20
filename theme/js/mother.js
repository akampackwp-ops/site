/* Generic UI — Mother JavaScript
 * رفتارهای عمومی و سبک نسل جدید صفحات؛ بدون وابستگی و بدون اجرای کد درون‌خطی.
 * قرارداد منوی موبایل: data-ui-menu-toggle + aria-controls + data-ui-menu-panel
 */
(() => {
  "use strict";

  const boot = () => {
    const root = document.documentElement;

    if (root.hasAttribute("data-ui-core-ready")) return;
    root.setAttribute("data-ui-core-ready", "true");

    const media = typeof window.matchMedia === "function"
      ? window.matchMedia("(max-width: 767.98px)")
      : null;

    const menuButtons = document.querySelectorAll("[data-ui-menu-toggle]");

    menuButtons.forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = panelId ? document.getElementById(panelId) : null;

      const site = button.closest(".site-root");
      if (!site || button.tagName !== "BUTTON" || !panel || !site.contains(panel) || !panel.matches("[data-ui-menu-panel]")) return;

      const matchingIds = Array.from(document.querySelectorAll("[id]"))
        .filter((element) => element.id === panelId);
      if (matchingIds.length !== 1) return;

      site.setAttribute("data-ui-menu-ready", "true");

      const isOpen = () => button.getAttribute("aria-expanded") === "true";

      const close = (restoreFocus = false) => {
        button.setAttribute("aria-expanded", "false");
        panel.setAttribute("data-ui-open", "false");
        if (restoreFocus) button.focus();
      };

      const open = () => {
        panel.setAttribute("data-ui-open", "true");
        button.setAttribute("aria-expanded", "true");
      };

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
        if (next && (button.contains(next) || panel.contains(next))) return;
        close();
      };

      button.addEventListener("focusout", closeOnFocusLeave);
      panel.addEventListener("focusout", closeOnFocusLeave);

      document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && isOpen()) {
          close(true);
        }
      });

      document.addEventListener("click", (event) => {
        if (!isOpen()) return;
        if (button.contains(event.target) || panel.contains(event.target)) return;
        close();
      });

      if (media) {
        const resetForViewport = (event) => {
          if (!event.matches) close();
        };

        if (typeof media.addEventListener === "function") {
          media.addEventListener("change", resetForViewport);
        } else if (typeof media.addListener === "function") {
          media.addListener(resetForViewport);
        }
      }

      close();
    });

    /* افشاسازی عمومی؛ دکمه و پنل باید با aria-controls به هم متصل باشند. */
    document.querySelectorAll("[data-ui-disclosure]").forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = panelId ? document.getElementById(panelId) : null;
      const site = button.closest(".site-root");
      if (!site || button.tagName !== "BUTTON" || !panel || !site.contains(panel)) return;
      if (!panel.matches("[data-ui-disclosure-panel]")) return;
      const matchingIds = Array.from(document.querySelectorAll("[id]"))
        .filter((element) => element.id === panelId);
      if (matchingIds.length !== 1) return;
      const setExpanded = (expanded) => {
        button.setAttribute("aria-expanded", String(expanded));
        panel.hidden = !expanded;
      };
      setExpanded(button.getAttribute("aria-expanded") === "true");
      button.addEventListener("click", () => {
        setExpanded(button.getAttribute("aria-expanded") !== "true");
      });
    });

    /* افشاسازی عمومی؛ دکمه و پنل باید با aria-controls به هم متصل باشند. */
    document.querySelectorAll("[data-ui-disclosure]").forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = panelId ? document.getElementById(panelId) : null;
      const site = button.closest(".site-root");
      if (!site || button.tagName !== "BUTTON" || !panel || !site.contains(panel)) return;
      if (!panel.matches("[data-ui-disclosure-panel]")) return;
      const matchingIds = Array.from(document.querySelectorAll("[id]"))
        .filter((element) => element.id === panelId);
      if (matchingIds.length !== 1) return;
      const setExpanded = (expanded) => {
        button.setAttribute("aria-expanded", String(expanded));
        panel.hidden = !expanded;
      };
      setExpanded(button.getAttribute("aria-expanded") === "true");
      button.addEventListener("click", () => {
        setExpanded(button.getAttribute("aria-expanded") !== "true");
      });
    });

    /* نمایش/پنهان‌سازی امن مقدار فیلد رمز عبور */
    document.querySelectorAll("[data-ui-password-toggle]").forEach((button) => {
      const inputId = button.getAttribute("aria-controls");
      const input = inputId ? document.getElementById(inputId) : null;
      const site = button.closest(".site-root");
      if (!site || button.tagName !== "BUTTON" || !input || !site.contains(input)) return;
      if (!input.matches('input[type="password"], input[type="text"]')) return;
      const matchingIds = Array.from(document.querySelectorAll("[id]"))
        .filter((element) => element.id === inputId);
      if (matchingIds.length !== 1) return;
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
