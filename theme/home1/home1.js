(() => {
 const cards=[...document.querySelectorAll('#products [data-product]')];
 const detail=document.getElementById('home1-detail');
 if(!cards.length||!detail)return;
 const image=document.getElementById('home1-detail-image');
 const title=document.getElementById('home1-detail-title');
 const description=document.getElementById('home1-detail-description');
 const points=document.getElementById('home1-detail-points');
 const index=document.getElementById('home1-detail-index');
 const back=detail.querySelector('.home1-back');
 const products={
  poly:{title:'فیلم پلی‌اتیلن',image:'img/5.webp',description:'فیلم پلی‌اتیلن برای پوشش و بسته‌بندی محصولات در کاربردهای گوناگون تولید می‌شود. رنگ، ضخامت و امکان چاپ می‌تواند بر اساس نیاز سفارش تعریف شود.',items:[['انتخاب رنگ','مشکی، آبی، قرمز، زرد و سبز'],['چاپ','امکان چاپ سفارشی بر اساس سفارش'],['کاربرد','پوشش و بسته‌بندی محصولات'],['سفارش','تعریف مشخصات متناسب با نوع مصرف']]},
  'stretch-clear':{title:'فیلم استرچ شفاف',image:'img/4.webp',description:'فیلم استرچ شفاف برای مهار و تثبیت بار روی پالت به کار می‌رود. ساختار چندلایه و ویژگی‌های کشسانی آن به حفظ یکپارچگی محموله در انبارداری و حمل کمک می‌کند.',items:[['ساختار','ساختار پنج‌لایه اعلام‌شده'],['میزان کشش','بیش از ۲۵۰٪ بر اساس مشخصات اعلام‌شده'],['کاربرد','تثبیت و مهار بار روی پالت'],['عملکرد','کمک به یکپارچگی محموله در جابه‌جایی']]},
  'stretch-color':{title:'فیلم استرچ رنگی',image:'img/3.webp',description:'فیلم استرچ رنگی برای بسته‌بندی و تثبیت بار با پوشش رنگی استفاده می‌شود و می‌تواند به تفکیک و شناسایی محموله‌ها در انبار و مسیر توزیع کمک کند.',items:[['رنگ‌بندی','رنگ‌های قابل انتخاب بر اساس سفارش'],['کاربرد','تثبیت و بسته‌بندی بار'],['تفکیک محموله','کمک به شناسایی و دسته‌بندی بارها'],['سفارش','انتخاب مشخصات متناسب با کاربرد']]},
  shrink:{title:'فیلم شیرینک',image:'img/2.webp',description:'فیلم شیرینک با اعمال حرارت جمع می‌شود و پوششی پیرامون محصول ایجاد می‌کند. انتخاب مشخصات آن باید با نوع کالا و تجهیزات بسته‌بندی هماهنگ باشد.',items:[['روش عملکرد','جمع‌شوندگی در اثر حرارت'],['کاربرد','ایجاد پوشش پیرامون محصولات'],['تجهیزات','متناسب با دستگاه و تونل حرارتی'],['تولید','خط تولید شیرینک راه‌اندازی‌شده در سال ۱۴۰۴']]}
 };
 let active=false;
 function fill(key){
  const p=products[key];if(!p)return;
  title.textContent=p.title;description.textContent=p.description;image.src=p.image;image.alt=p.title;index.textContent=String(Object.keys(products).indexOf(key)+1).padStart(2,'0')+' / 04';
  points.replaceChildren(...p.items.map(([a,b])=>{const el=document.createElement('div');el.className='home1-detail-point';const strong=document.createElement('b');strong.textContent=a;const span=document.createElement('span');span.textContent=b;el.append(strong,span);return el;}));
 }
 function open(card){
  const key=card.dataset.product;if(!products[key])return;
  fill(key);
  const source=card.querySelector('img');const start=source.getBoundingClientRect();
  detail.classList.add('is-visible');detail.setAttribute('aria-hidden','false');
  document.body.classList.add('home1-product-mode');active=true;
  const target=image.getBoundingClientRect();
  const flight=source.cloneNode();flight.className='home1-flight';flight.style.top=start.top+'px';flight.style.left=start.left+'px';flight.style.width=start.width+'px';flight.style.height=start.height+'px';flight.style.borderRadius='0';document.body.append(flight);
  image.style.visibility='hidden';
  requestAnimationFrame(()=>{flight.style.top=target.top+'px';flight.style.left=target.left+'px';flight.style.width=target.width+'px';flight.style.height=target.height+'px';flight.style.borderRadius='0';});
  const finish=()=>{flight.remove();image.style.visibility='';detail.scrollIntoView({behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'start'});};
  flight.addEventListener('transitionend',finish,{once:true});setTimeout(()=>{if(flight.isConnected)finish();},750);
 }
 function close(){
  if(!active)return;active=false;
  detail.classList.remove('is-visible');detail.setAttribute('aria-hidden','true');document.body.classList.remove('home1-product-mode');
  window.scrollTo({top:document.getElementById('products').offsetTop-20,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});
 }
 cards.forEach(card=>{card.addEventListener('click',()=>open(card));card.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();open(card);}})});
 back.addEventListener('click',close);
 document.addEventListener('keydown',e=>{if(e.key==='Escape')close();});
})();