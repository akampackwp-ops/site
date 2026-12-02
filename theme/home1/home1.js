(() => {
 const cards=[...document.querySelectorAll('#products [data-product]')],detail=document.getElementById('home1-detail');
 if(!cards.length||!detail)return;
 const image=document.getElementById('home1-detail-image'),title=document.getElementById('home1-detail-title'),description=document.getElementById('home1-detail-description'),points=document.getElementById('home1-detail-points'),index=document.getElementById('home1-detail-index'),back=detail.querySelector('.home1-back'),wrap=detail.querySelector('.home1-detail-wrap'),reduce=matchMedia('(prefers-reduced-motion: reduce)').matches;
 const products={
 poly:{title:'فیلم پلی‌اتیلن',image:'img/5.webp',lead:'این متن و تصاویر صرفاً برای نمایش نمونه طراحی و انیمیشن هستند و محتوای واقعی محصول نیستند.',points:[['ساختار و ترکیب','ساختار فیلم بر اساس نیاز محصول و شرایط مصرف تعریف می‌شود.'],['رنگ‌بندی','امکان بررسی رنگ‌های مختلف و انتخاب گزینه مناسب سفارش.'],['چاپ سفارشی','قابلیت برنامه‌ریزی برای چاپ و هویت بصری بسته‌بندی.'],['موارد مصرف','پوشش، جداسازی، محافظت و بسته‌بندی محصولات متنوع.']]},
 'stretch-clear':{title:'فیلم استرچ شفاف',image:'img/4.webp',lead:'نمونه آزمایشی صفحه فیلم استرچ شفاف؛ متن‌ها برای نمایش چیدمان هستند و مشخصات قطعی محصول محسوب نمی‌شوند.',points:[['ساختار چندلایه','معرفی ساختار و لایه‌های فیلم در این قسمت قرار می‌گیرد.'],['میزان کشسانی','توضیح ویژگی‌های کششی و رفتار فیلم هنگام بسته‌بندی.'],['پایداری بار','شرح نقش فیلم در مهار و تثبیت محموله روی پالت.'],['سفارشی‌سازی','اطلاعات عرض، ضخامت، وزن رول و نوع بسته‌بندی سفارش.']]},
 'stretch-color':{title:'فیلم استرچ رنگی',image:'img/3.webp',lead:'نمونه آزمایشی صفحه محصول فیلم استرچ رنگی؛ متن‌ها و توضیحات صرفاً محتوای نمایشی هستند.',points:[['تنوع رنگ','معرفی طیف رنگ‌های قابل ارائه در سفارش.'],['شناسایی محموله','توضیح کاربرد رنگ در تفکیک و شناسایی بارها.'],['تثبیت بار','شرح کاربرد فیلم در بسته‌بندی و نگهداری محموله.'],['مشخصات سفارش','فضای معرفی ابعاد، ضخامت و ویژگی‌های سفارشی.']]},
 shrink:{title:'فیلم شیرینک',image:'img/2.webp',lead:'نمونه آزمایشی صفحه کامل فیلم شیرینک؛ محتوای بلند شامل معرفی، تصاویر، مزایا، مشخصات، کاربردها و فرایند مصرف در همین فضا نمایش داده می‌شود.',points:[['عملکرد حرارتی','توضیح نحوه جمع‌شوندگی فیلم در اثر حرارت.'],['ظاهر بسته‌بندی','شرح نقش فیلم در ایجاد پوشش منظم پیرامون محصول.'],['سازگاری با دستگاه','اطلاعات مربوط به دستگاه، تونل حرارتی و شرایط بسته‌بندی.'],['سفارشی‌سازی','معرفی گزینه‌های قابل بررسی متناسب با نوع کالا.']]}
 };
 const sample='این متن نمونه برای شبیه‌سازی یک صفحه محصول طولانی نوشته شده است. در نسخه واقعی، این بخش با توضیحات تأییدشده محصول، اطلاعات فنی، مزیت‌های کاربردی و محتوای اختصاصی آکام‌پک جایگزین می‌شود. ساختار به‌گونه‌ای طراحی شده که بتوان متن‌های بلند، تیترهای متعدد و تصاویر متنوع را بدون ایجاد چند صفحه متوالی در همین فضای مشترک نمایش داد.';
 const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
 function makeSection(kicker,heading,lead){const s=el('section','home1-section'),w=el('div','wrap'),head=el('div','home1-section-head'),left=el('div');left.append(el('span','home1-eyebrow',kicker),el('h2','',heading));head.append(left,el('p','',lead||sample));w.append(head);s.append(w);return {s,w};}
 function build(p){
  const root=el('div','home1-full-content');let a=makeSection('PRODUCT OVERVIEW / 01','نگاهی کامل به '+p.title,sample),story=el('div','home1-story'),photo=el('img');photo.src=p.image;photo.alt=p.title;let copy=el('div','home1-story-copy');[sample,sample,sample].forEach(t=>copy.append(el('p','',t)));story.append(photo,copy);a.w.append(story);root.append(a.s);
  a=makeSection('PRODUCT GALLERY / 02','تصاویر و جزئیات محصول',sample);let gallery=el('div','home1-gallery');[p.image,'img/3.webp','img/4.webp'].forEach((src,i)=>{let im=el('img');im.src=src;im.alt='تصویر نمونه محصول '+(i+1);gallery.append(im);});a.w.append(gallery);root.append(a.s);
  a=makeSection('KEY BENEFITS / 03','ویژگی‌ها و مزیت‌های محصول',sample);let features=el('div','home1-feature-grid');[['طراحی متناسب با مصرف','در این بخش درباره تناسب ویژگی‌های محصول با نوع کاربرد توضیح داده می‌شود.'],['کیفیت و یکنواختی','فضای معرفی کنترل کیفیت، یکنواختی محصول و معیارهای ارزیابی.'],['امکان سفارش‌سازی','توضیح گزینه‌های قابل تنظیم بر اساس نیاز مشتری و شرایط خط بسته‌بندی.'],['حفاظت از کالا','شرح نقش محصول در محافظت از کالا در زمان نگهداری و جابه‌جایی.'],['بهره‌وری بسته‌بندی','توضیح تأثیر انتخاب صحیح فیلم بر سرعت و نظم فرایند بسته‌بندی.'],['پشتیبانی تخصصی','معرفی خدمات مشاوره برای انتخاب مشخصات مناسب.']].forEach(x=>{let f=el('article','home1-feature');f.append(el('b','',x[0]),el('p','',x[1]));features.append(f);});a.w.append(features);root.append(a.s);
  a=makeSection('TECHNICAL INFORMATION / 04','مشخصات فنی',sample);let specs=el('div','home1-specs');[['عنوان مشخصه','مقدار نمونه'],['ضخامت','قابل تعیین بر اساس سفارش'],['عرض رول','متناسب با کاربرد'],['نوع بسته‌بندی','رول صنعتی'],['رنگ و ظاهر','بر اساس مدل محصول'],['شرایط نگهداری','در محیط خشک و دور از تابش مستقیم']].forEach(x=>{let f=el('div','home1-spec');f.append(el('b','',x[0]),el('span','',x[1]));specs.append(f);});a.w.append(specs,el('div','home1-note','توجه: تمام مقادیر و توضیحات این نمونه نمایشی هستند و نباید به‌عنوان مشخصات فنی واقعی محصول برداشت شوند.'));root.append(a.s);
  a=makeSection('APPLICATIONS / 05','کاربردها و صنایع مصرف‌کننده',sample);let uses=el('div','home1-uses');[['صنایع غذایی','نمونه توضیح درباره بسته‌بندی و محافظت از محصولات غذایی.'],['آب و نوشیدنی','نمونه توضیح درباره آماده‌سازی و بسته‌بندی محصولات نوشیدنی.'],['صنایع دارویی','نمونه توضیح درباره نیازهای بسته‌بندی در زنجیره تأمین.'],['صنایع تولیدی','نمونه توضیح درباره بسته‌بندی و جابه‌جایی کالاهای صنعتی.']].forEach(x=>{let f=el('div','home1-use');f.append(el('b','',x[0]),el('span','',x[1]));uses.append(f);});a.w.append(uses);root.append(a.s);
  a=makeSection('HOW TO CHOOSE / 06','چطور مشخصات مناسب را انتخاب کنیم؟',sample);story=el('div','home1-story');copy=el('div','home1-story-copy');[sample,sample,sample].forEach(t=>copy.append(el('p','',t)));photo=el('img');photo.src='img/5.webp';photo.alt='تصویر تکمیلی نمونه';story.append(copy,photo);a.w.append(story);root.append(a.s);
  a=makeSection('CONTACT / 07','برای انتخاب محصول مناسب مشاوره بگیرید','این بخش در نسخه نهایی به اطلاعات تماس و مسیر ارتباط با واحد فروش متصل می‌شود.');let cta=el('div','home1-end-cta'),ct=el('div');ct.append(el('h2','','گفت‌وگو با کارشناسان فروش'),el('p','',sample));let link=el('a','','درخواست مشاوره و استعلام ↗');link.href='https://akampack.com/contact-us/';cta.append(ct,link);a.w.append(cta);root.append(a.s);return root;
 }
 function fill(key){const p=products[key];title.textContent=p.title;description.textContent=p.lead;image.src=p.image;image.alt=p.title;index.textContent=String(Object.keys(products).indexOf(key)+1).padStart(2,'0')+' / 04';points.replaceChildren(...p.points.map(([x,y])=>{let n=el('div','home1-detail-point');n.append(el('b','',x),el('span','',y));return n;}));wrap.querySelector('.home1-full-content')?.remove();wrap.append(build(p));}
 const wait=ms=>new Promise(resolve=>setTimeout(resolve,reduce?0:ms));
 let active=false,busy=false,activeCard=null,savedOverflow='';
 function lock(){savedOverflow=document.body.style.overflow;document.body.style.overflow='hidden';}
 function unlock(){document.body.style.overflow=savedOverflow;}
 async function transition(update){
  if(!reduce&&typeof document.startViewTransition==='function'){
   const t=document.startViewTransition(update);
   try{await t.finished;}catch(_){}
  }else{
   update();
   await wait(520);
  }
 }
 async function open(card){
  const key=card.dataset.product;if(!products[key]||busy||active)return;
  busy=true;active=true;activeCard=card;fill(key);lock();detail.scrollTop=0;
  const source=card.querySelector('img');
  if(source)source.style.viewTransitionName='home1-product-flight';
  await transition(()=>{
   if(source)source.style.viewTransitionName='none';
   image.style.viewTransitionName='home1-product-flight';
   detail.classList.add('is-visible');detail.setAttribute('aria-hidden','false');
   document.body.classList.add('home1-product-mode');
  });
  image.style.viewTransitionName='none';
  detail.classList.add('is-ready');
  await wait(560);busy=false;
 }
 async function close(){
  if(!active||busy)return;
  busy=true;
  const target=activeCard?.querySelector('img');
  image.style.viewTransitionName='home1-product-flight';
  if(target)target.style.viewTransitionName='none';
  detail.classList.remove('is-ready');
  await wait(120);
  await transition(()=>{
   image.style.viewTransitionName='none';
   if(target)target.style.viewTransitionName='home1-product-flight';
   detail.classList.remove('is-visible');detail.setAttribute('aria-hidden','true');
   document.body.classList.remove('home1-product-mode');
  });
  if(target)target.style.viewTransitionName='none';
  unlock();detail.scrollTop=0;wrap.querySelector('.home1-full-content')?.remove();
  active=false;busy=false;activeCard=null;
 }
 cards.forEach(card=>{
  card.addEventListener('click',()=>open(card));
  card.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();open(card);}});
 });
 back.addEventListener('click',close);
 document.addEventListener('keydown',e=>{if(e.key==='Escape')close();});
})();