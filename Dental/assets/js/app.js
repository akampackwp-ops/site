(() => {
  const menuButton = document.querySelector(".menu-toggle");
  const nav = document.querySelector(".main-nav");
  if (menuButton && nav) {
    menuButton.addEventListener("click", () => {
      const open = nav.classList.toggle("open");
      menuButton.setAttribute("aria-expanded", String(open));
      menuButton.setAttribute("aria-label", open ? "بستن منو" : "باز کردن منو");
    });
    nav.querySelectorAll("a").forEach(link => link.addEventListener("click", () => {
      nav.classList.remove("open");
      menuButton.setAttribute("aria-expanded", "false");
      menuButton.setAttribute("aria-label", "باز کردن منو");
    }));
    document.addEventListener("click", event => {
      if (!nav.contains(event.target) && !menuButton.contains(event.target)) {
        nav.classList.remove("open");
        menuButton.setAttribute("aria-expanded", "false");
      }
    });
  }

  const revealItems = document.querySelectorAll(".reveal");
  if ("IntersectionObserver" in window) {
    const observer = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          entry.target.classList.add("is-visible");
          observer.unobserve(entry.target);
        }
      });
    }, { threshold: 0.1, rootMargin: "0px 0px -30px 0px" });
    revealItems.forEach(item => observer.observe(item));
  } else {
    revealItems.forEach(item => item.classList.add("is-visible"));
  }

  const form = document.getElementById("booking-form");
  const status = document.getElementById("form-status");
  if (!form || !status) return;

  const dateInput = form.elements.date;
  if (dateInput) dateInput.min = new Date().toISOString().slice(0, 10);

  const setStatus = (message, type) => {
    status.textContent = message;
    status.classList.remove("is-error", "is-success");
    if (type) status.classList.add(type);
  };
  const toEnglishDigits = value => value.replace(/[۰-۹]/g, digit => "۰۱۲۳۴۵۶۷۸۹".indexOf(digit)).replace(/[٠-٩]/g, digit => "٠١٢٣٤٥٦٧٨٩".indexOf(digit));

  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (!form.reportValidity()) return;
    const data = Object.fromEntries(new FormData(form).entries());
    data.phone = toEnglishDigits(String(data.phone || "").replace(/\s|-/g, ""));
    if (!/^09\d{9}$/.test(data.phone)) {
      setStatus("شماره موبایل باید با ۰۹ شروع شود و ۱۱ رقم باشد.", "is-error");
      form.elements.phone.focus();
      return;
    }
    const submit = form.querySelector("button[type=submit]");
    submit.disabled = true;
    submit.querySelector("span:first-child").textContent = "در حال ثبت درخواست...";
    setStatus("در حال ارسال درخواست شما هستیم…");
    try {
      const response = await fetch("api/booking.php", {
        method: "POST",
        headers: { "Content-Type": "application/json", "Accept": "application/json" },
        body: JSON.stringify(data)
      });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || "ثبت درخواست انجام نشد.");
      form.reset();
      setStatus("درخواست شما ثبت شد. برای هماهنگی نهایی، مطب با شما تماس می‌گیرد.", "is-success");
    } catch (error) {
      setStatus(error.message || "ارتباط با سرور برقرار نشد. لطفاً با مطب تماس بگیرید.", "is-error");
    } finally {
      submit.disabled = false;
      submit.querySelector("span:first-child").textContent = "ثبت درخواست نوبت";
    }
  });
})();