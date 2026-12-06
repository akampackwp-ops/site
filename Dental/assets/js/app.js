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

/* Responsive layout and booking interactions for index2.html */
(()=>{
 const body=document.body,nav=document.querySelector('#main-nav'),toggle=document.querySelector('.menu-toggle'),shade=document.querySelector('.nav-shade'),navClose=document.querySelector('.nav-close');
 const setMenu=open=>{nav.classList.toggle('open',open);shade.classList.toggle('open',open);toggle.setAttribute('aria-expanded',String(open));toggle.setAttribute('aria-label',open?'بستن منو':'باز کردن منو');body.classList.toggle('locked',open)};
 toggle.addEventListener('click',()=>setMenu(!nav.classList.contains('open')));
 navClose.addEventListener('click',()=>setMenu(false));shade.addEventListener('click',()=>setMenu(false));
 nav.querySelectorAll('a').forEach(link=>link.addEventListener('click',()=>setMenu(false)));
 document.addEventListener('keydown',e=>{if(e.key==='Escape'){setMenu(false);closeModal()}});
 window.addEventListener('resize',()=>{if(window.innerWidth>850)setMenu(false)});
 const modal=document.querySelector('[data-modal]'),form=document.querySelector('[data-booking-form]'),status=form.querySelector('[data-status]'),submit=form.querySelector('[type="submit"]');
 let previousFocus=null;
 const openModal=()=>{previousFocus=document.activeElement;modal.hidden=false;body.classList.add('locked');modal.querySelector('input[name="name"]').focus()};
 const closeModal=()=>{if(modal.hidden)return;modal.hidden=true;body.classList.remove('locked');previousFocus?.focus()};
 document.querySelectorAll('[data-open-booking]').forEach(button=>button.addEventListener('click',openModal));
 modal.querySelectorAll('[data-close-booking]').forEach(button=>button.addEventListener('click',closeModal));
 form.addEventListener('submit',async event=>{
  event.preventDefault();if(!form.reportValidity())return;
  status.textContent='در حال ارسال درخواست…';submit.disabled=true;
  try{
   const response=await fetch('api/booking.php',{method:'POST',body:new FormData(form),headers:{Accept:'application/json'}});
   const result=await response.json().catch(()=>({success:false,message:'پاسخ معتبری از سرور دریافت نشد.'}));
   if(!response.ok||result.success===false)throw new Error(result.message||'ثبت درخواست انجام نشد. لطفاً تلفنی تماس بگیرید.');
   status.textContent=result.message||'درخواست شما ثبت شد؛ برای هماهنگی نهایی با شما تماس گرفته می‌شود.';form.reset();
  }catch(error){status.textContent=error.message||'ارتباط برقرار نشد؛ لطفاً تلفنی تماس بگیرید.'}
  finally{submit.disabled=false}
 });
})();
