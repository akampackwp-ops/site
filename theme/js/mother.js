/* =========================================================
   AKAMPACK | مادر رفتارهای تعاملی
   فقط رفتارهای عمومی؛ بدون وابستگی به شماره صفحه یا کلاس دمو
========================================================= */
(() => {
  "use strict";

  // منوی واکنش‌گرا: در هر هدر مستقل عمل می‌کند.
  document.querySelectorAll("[data-menu-toggle]").forEach((button) => {
    const header = button.closest("[data-site-header], .site-header") || button.parentElement;
    const nav = header?.querySelector("[data-main-nav]");
    if (!nav) return;

    const closeMenu = () => {
      nav.classList.remove("is-open");
      button.setAttribute("aria-expanded", "false");
    };

    button.addEventListener("click", () => {
      const open = !nav.classList.contains("is-open");
      nav.classList.toggle("is-open", open);
      button.setAttribute("aria-expanded", String(open));
    });

    nav.addEventListener("click", (event) => {
      if (event.target.closest("a")) closeMenu();
    });

    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") closeMenu();
    });

    document.addEventListener("click", (event) => {
      if (!header.contains(event.target)) closeMenu();
    });
  });

  // ویدئوهای پس‌زمینه: احترام به تنظیم کاهش حرکت و وضعیت تب.
  const videos = document.querySelectorAll("[data-background-video]");
  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)");

  const syncVideos = () => {
    videos.forEach((video) => {
      if (reduceMotion.matches || document.hidden) {
        video.pause();
        return;
      }
      if (video.paused) video.play().catch(() => {});
    });
  };

  if (videos.length) {
    syncVideos();
    document.addEventListener("visibilitychange", syncVideos);
    reduceMotion.addEventListener?.("change", syncVideos);
  }
})();
