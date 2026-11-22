/* Mother JS */
(() => {
  "use strict";

  const boot = () => {
    const root = document.documentElement;

    if (root.hasAttribute("data-ui-core-ready")) return;
    root.setAttribute("data-ui-core-ready", "true");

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
    if (document.querySelector("[data-ui-menu-toggle], [data-ui-disclosure]")) {
      document.addEventListener("keydown", (event) => {
        if (event.key !== "Escape") return;
        const active = document.activeElement;
        let activeDisclosure = null;
        for (const disclosure of disclosures) {
          if (disclosure.button.getAttribute("aria-expanded") !== "true") continue;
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
        const clickedMenuToggle = target?.closest?.("[data-ui-menu-toggle]");
        menus.forEach((menu) => {
          if (menu.isOpen() && !menu.button.contains(target) &&
              !menu.panel.contains(target) && !clickedMenuToggle) menu.close();
        });
        disclosures.forEach((disclosure) => {
          const isOpen = disclosure.button.getAttribute("aria-expanded") === "true";
          if (isOpen && !disclosure.button.contains(target) && !disclosure.panel.contains(target)) {
            disclosure.setExpanded(false);
          }
        });
      });
    }

    const menuButtons = document.querySelectorAll("[data-ui-menu-toggle]");

    menuButtons.forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = getUniqueTarget(panelId);

      if (button.tagName !== "BUTTON" || !panel || !panel.matches("[data-ui-menu-panel]")) return;

      button.setAttribute("data-ui-menu-ready", "true");
      panel.setAttribute("data-ui-menu-ready", "true");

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

    /* Disclosure control */
    document.querySelectorAll("[data-ui-disclosure]").forEach((button) => {
      const panelId = button.getAttribute("aria-controls");
      const panel = getUniqueTarget(panelId);
      if (button.tagName !== "BUTTON" || !panel) return;
      if (!panel.matches("[data-ui-disclosure-panel]")) return;
      const setExpanded = (expanded) => {
        button.setAttribute("aria-expanded", String(expanded));
        panel.hidden = !expanded;
      };
      disclosures.push({ button, panel, setExpanded });
      setExpanded(button.getAttribute("aria-expanded") === "true");
      button.addEventListener("click", () => {
        setExpanded(button.getAttribute("aria-expanded") !== "true");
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

    /* Shared reveal animation, matching the proven theme/4.html behavior. */
    const revealItems = document.querySelectorAll(".reveal");
    const motionPreference = typeof window.matchMedia === "function"
      ? window.matchMedia("(prefers-reduced-motion: reduce)")
      : null;

    if (revealItems.length) {
      const showAll = () => revealItems.forEach((item) => item.classList.add("visible"));

      if (motionPreference?.matches || !("IntersectionObserver" in window)) {
        showAll();
      } else {
        const revealObserver = new IntersectionObserver((entries, observer) => {
          entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            entry.target.classList.add("visible");
            observer.unobserve(entry.target);
          });
        }, { threshold: 0.12 });

        revealItems.forEach((item) => revealObserver.observe(item));

        if (motionPreference) {
          const respectMotionPreference = (event) => {
            if (!event.matches) return;
            revealObserver.disconnect();
            showAll();
          };
          if (typeof motionPreference.addEventListener === "function") {
            motionPreference.addEventListener("change", respectMotionPreference);
          } else if (typeof motionPreference.addListener === "function") {
            motionPreference.addListener(respectMotionPreference);
          }
        }
      }
    }
    
    /* Legacy animation compatibility for archived demo pages only. */
    const legacyItems = [...document.querySelectorAll(".animate_when_almost_visible, .start_animation, [data-reveal]")];
    const activateLegacy = (item) => {
      item.classList.add("start_animation");
      item.removeAttribute("data-animation-pending");
      item.removeAttribute("data-reveal-pending");
      item.setAttribute("data-animation-visible", "");
      item.setAttribute("data-reveal-visible", "");
    };
    const setLegacyDelay = (item) => {
      const explicitDelay = item.getAttribute("data-delay");
      const legacyDelay = item.getAttribute("data-reveal-delay");
      let delay = explicitDelay !== null ? Number(explicitDelay) : NaN;
      if (!Number.isFinite(delay) && legacyDelay !== null) {
        const step = Number(legacyDelay);
        delay = Number.isFinite(step) ? step * 90 : 0;
      }
      if (Number.isFinite(delay)) {
        item.style.setProperty("--animation-delay", String(Math.min(2000, Math.max(0, delay))) + "ms");
      }
    };
    if (legacyItems.length) {
      const showLegacy = () => legacyItems.forEach(activateLegacy);
      if (motionPreference?.matches || !("IntersectionObserver" in window)) {
        showLegacy();
      } else {
        const legacyObserver = new IntersectionObserver((entries, observer) => {
          entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            activateLegacy(entry.target);
            observer.unobserve(entry.target);
          });
        }, { threshold: 0.12, rootMargin: "0px 0px -48px 0px" });
        legacyItems.forEach((item) => {
          setLegacyDelay(item);
          item.setAttribute("data-animation-pending", "");
          if (item.hasAttribute("data-reveal")) item.setAttribute("data-reveal-pending", "");
          legacyObserver.observe(item);
        });
        if (motionPreference) {
          const respectLegacyMotionPreference = (event) => {
            if (!event.matches) return;
            legacyObserver.disconnect();
            showLegacy();
          };
          if (typeof motionPreference.addEventListener === "function") {
            motionPreference.addEventListener("change", respectLegacyMotionPreference);
          } else if (typeof motionPreference.addListener === "function") {
            motionPreference.addListener(respectLegacyMotionPreference);
          }
        }
      }
    }
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot, { once: true });
  } else {
    boot();
  }
})();
