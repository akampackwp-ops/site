/* Mother JS */
(() => {
  "use strict";

  let booted = false;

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
        panel.hidden = media ? media.matches : false;
        if (restoreFocus) button.focus();
      };

      const open = () => {
        panel.hidden = false;
        openState = true;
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
      let openState = false;
      const setExpanded = (expanded) => {
        openState = expanded;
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

    /* Shared scroll reveal */
    const revealItems = Array.from(document.querySelectorAll(".reveal"));
    const motionPreference = typeof window.matchMedia === "function"
      ? window.matchMedia("(prefers-reduced-motion: reduce)")
      : null;

    if (revealItems.length) {
      const showAll = () => revealItems.forEach((item) => item.classList.add("visible"));

      if (motionPreference?.matches || typeof window.IntersectionObserver !== "function") {
        showAll();
      } else {
        const revealObserver = new IntersectionObserver((entries, observer) => {
          entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            entry.target.classList.add("visible");
            observer.unobserve(entry.target);
          });
        }, { threshold: 0, rootMargin: "0px 0px -8% 0px" });

        revealItems.forEach((item) => revealObserver.observe(item));
        root.setAttribute("data-reveal-ready", "");

        const revealVisibleOnLoad = () => {
          revealItems.forEach((item) => {
            if (item.classList.contains("visible")) return;
            if (item.getBoundingClientRect().top >= window.innerHeight * 0.92) return;
            item.classList.add("visible");
            revealObserver.unobserve(item);
          });
        };

        if (typeof window.requestAnimationFrame === "function") {
          window.requestAnimationFrame(revealVisibleOnLoad);
        } else {
          revealVisibleOnLoad();
        }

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

  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot, { once: true });
  } else {
    boot();
  }
})();
