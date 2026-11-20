/* =========================================================
   AKAMPACK — CENTRAL JAVASCRIPT
   Shared interactions for demos 50, 51 and 52.
   No demo-only code is included unless clearly labelled.
========================================================= */
(() => {
  "use strict";

  const menuButton = document.querySelector("[data-menu-toggle]");
  const navigation = document.querySelector("[data-main-nav]");

  if (menuButton && navigation) {
    menuButton.addEventListener("click", () => {
      const isOpen = navigation.classList.toggle("is-open");
      menuButton.setAttribute("aria-expanded", String(isOpen));
      menuButton.setAttribute("aria-label", isOpen ? "بستن منو" : "باز کردن منو");
    });

    navigation.addEventListener("click", (event) => {
      if (event.target.closest("a")) {
        navigation.classList.remove("is-open");
        menuButton.setAttribute("aria-expanded", "false");
      }
    });

    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        navigation.classList.remove("is-open");
        menuButton.setAttribute("aria-expanded", "false");
      }
    });
  }

  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  document.querySelectorAll("[data-background-video]").forEach((video) => {
    if (reduceMotion) {
      video.pause();
      video.removeAttribute("autoplay");
      return;
    }
    const playVideo = () => video.play().catch(() => {});
    if (document.visibilityState === "visible") playVideo();
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState === "visible") playVideo();
      else video.pause();
    });
  });
})();
