/* AkamPack — Mother JavaScript
 * رفتارهای عمومی و سبک نسل جدید صفحات؛ بدون وابستگی و بدون اجرای کد درون‌خطی.
 * قرارداد منوی موبایل: data-ak-menu-toggle + aria-controls + data-ak-menu-panel
 */
(() => {
  "use strict";

  const boot = () => {
    const root = document.documentElement;

    if (root.hasAttribute("data-ak-mother-ready")) return;
    root.setAttribute("data-ak-mother-ready", "true");

    const media = typeof window.matchMedia === "function"
      ? window.matchMedia("(max-width: 767.98px)")
      : null;

    const menuButtons = document.querySelectorAll("[data-ak-menu-toggle]");

    menuButtons.forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = panelId ? document.getElementById(panelId) : null;

      const site = button.closest(".ak-site");
      if (!site || !panel || !site.contains(panel) || !panel.matches("[data-ak-menu-panel]")) return;

      const isOpen = () => button.getAttribute("aria-expanded") === "true";

      const close = (restoreFocus = false) => {
        button.setAttribute("aria-expanded", "false");
        panel.setAttribute("data-ak-open", "false");
        if (restoreFocus) button.focus();
      };

      const open = () => {
        panel.setAttribute("data-ak-open", "true");
        button.setAttribute("aria-expanded", "true");
      };

      button.addEventListener("click", () => {
        if (isOpen()) close();
        else open();
      });

      panel.addEventListener("click", (event) => {
        const link = event.target?.closest?.("a");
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
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot, { once: true });
  } else {
    boot();
  }
})();
