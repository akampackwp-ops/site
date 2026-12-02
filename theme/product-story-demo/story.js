(() => {
  const cards = [...document.querySelectorAll(".product-card")];
  const frame = document.getElementById("story-frame");
  const flight = document.getElementById("image-flight");
  const world = document.getElementById("product-world");
  const visual = document.getElementById("world-visual");
  const title = document.getElementById("world-title");
  const kicker = document.getElementById("world-kicker");
  const description = document.getElementById("world-description");
  const number = document.getElementById("world-number");
  const stageName = document.getElementById("stage-name");
  const stageCount = document.getElementById("stage-count");
  const dots = [...document.querySelectorAll(".stage-dot")];
  const previous = document.getElementById("prev-stage");
  const next = document.getElementById("next-stage");
  const reset = document.getElementById("reset-stage");
  const names = ["انتخاب محصول","بیدارشدن قاب کارت","گسترش قاب تا مرز صحنه","حرکت پیوسته تصویر","ورود عنوان و توضیحات","کشف لایه‌های محصول","آماده‌شدن برای بازگشت","بازگشت به نقطه شروع"];
  const products = {
    poly:{title:"فیلم پلی‌اتیلن",kicker:"POLY FILM / 01",description:"راهکاری برای پوشش و بسته‌بندی محصولات با امکان انتخاب رنگ و قابلیت چاپ متناسب با سفارش.",image:"../img/5.webp"},
    clear:{title:"فیلم استرچ شفاف",kicker:"CLEAR STRETCH / 02",description:"برای مهار و تثبیت بار روی پالت؛ با ویژگی‌های کشسانی و ساختار چندلایه.",image:"../img/4.webp"},
    color:{title:"فیلم استرچ رنگی",kicker:"COLOR STRETCH / 03",description:"پوشش رنگی برای بسته‌بندی، تفکیک و شناسایی محموله‌ها در فرایند انبارداری.",image:"../img/3.webp"},
    shrink:{title:"فیلم شیرینک",kicker:"SHRINK FILM / 04",description:"فیلم حرارتی برای ایجاد پوششی پیرامون محصولات با مشخصاتی متناسب با نوع کالا و دستگاه.",image:"../img/2.webp"}
  };
  let selected = null;
  let stage = 0;
  let movingImage = null;
  let flightReturnRect = null;
  const reduced = matchMedia("(prefers-reduced-motion: reduce)").matches;

  function setRect(element, rect) {
    Object.assign(element.style,{top:rect.top+"px",left:rect.left+"px",width:rect.width+"px",height:rect.height+"px"});
  }
  function cardImage(card){return card.querySelector("img");}
  function selectProduct(card) {
    if(selected && selected!==card) restoreImage();
    selected=card;
    cards.forEach(item=>item.classList.toggle("is-selected",item===card));
    const data=products[card.dataset.product];
    title.textContent=data.title;kicker.textContent=data.kicker;description.textContent=data.description;
    number.textContent=String(cards.indexOf(card)+1).padStart(2,"0")+" — 04";
    if(stage===0) setStage(1);
  }
  let imageOrigin = null;
  function moveImageToWorld() {
    if(!selected || movingImage) return;
    const image=cardImage(selected);
    const start=image.getBoundingClientRect();
    imageOrigin={parent:image.parentElement,next:image.nextSibling,rect:start};
    movingImage=image;
    setRect(flight,start);
    flight.replaceChildren(image);
    flight.style.opacity="1";
    image.style.width="100%";
    image.style.height="100%";
    image.style.objectFit="contain";
    image.style.maxWidth="none";
    requestAnimationFrame(()=>requestAnimationFrame(()=>{
      const target=visual.getBoundingClientRect();
      setRect(flight,target);
    }));
  }
  function restoreImage() {
    if(!selected || !movingImage || !imageOrigin) return;
    const image=movingImage;
    const target=imageOrigin.parent.getBoundingClientRect();
    setRect(flight,visual.getBoundingClientRect());
    requestAnimationFrame(()=>requestAnimationFrame(()=>{
      setRect(flight,target);
    }));
    const done=()=>{
      imageOrigin.parent.insertBefore(image,imageOrigin.next);
      image.style.cssText="";
      flight.style.opacity="0";
      movingImage=null;
      imageOrigin=null;
      flight.removeEventListener("transitionend",onEnd);
    };
    const onEnd=event=>{if(event.target===flight && event.propertyName==="height")done();};
    flight.addEventListener("transitionend",onEnd);
    if(reduced) done();
  }
  function updateFrame() {
    if(!selected) return;
    const card=selected.getBoundingClientRect();
    const main=document.getElementById("story-main").getBoundingClientRect();
    const target=stage<3?card:{top:16,left:16,width:innerWidth-32,height:innerHeight-32};
    setRect(frame,target);
    frame.style.opacity=stage>=1?"1":"0";
    if(stage>=2) {
      frame.style.top="16px";frame.style.left="16px";frame.style.width=(innerWidth-32)+"px";frame.style.height=(innerHeight-32)+"px";
    }
    if(stage>=3) {
      const mainTop=Math.max(0,main.top);
      frame.style.top="16px";frame.style.left="16px";frame.style.width=(innerWidth-32)+"px";frame.style.height=(innerHeight-32)+"px";
      frame.style.opacity="1";
    }
  }
  function setStage(value) {
    const nextStage=Math.max(0,Math.min(7,value));
    if(nextStage>0 && !selected) selectProduct(cards[0]);
    const old=stage;
    stage=nextStage;
    document.body.className=document.body.className.replace(/\bstage-\d\b/g,"").trim();
    if(stage>0) document.body.classList.add("stage-"+stage);
    stageName.textContent=String(stage+1).padStart(2,"0")+" · "+names[stage];
    stageCount.textContent=String(stage+1).padStart(2,"0")+" / 08";
    dots.forEach((dot,index)=>dot.classList.toggle("active",index===stage));
    previous.disabled=stage===0;
    next.disabled=stage===7;
    next.textContent=stage===7?"پایان مسیر":"مرحله بعد ←";
    if(stage>=2) updateFrame(); else {frame.style.opacity="0";}
    if(stage>=3 && old<3) {
      world.classList.add("is-open");
      window.scrollTo({top:Math.max(0,document.getElementById("product-stage").offsetTop-20),behavior:reduced?"auto":"smooth"});
      moveImageToWorld();
    }
    if(stage<=2 && old>=3) {
      restoreImage();
      world.classList.remove("is-open");
    }
    if(stage>=4) document.getElementById("world-copy").classList.add("is-visible");
    else document.getElementById("world-copy").classList.remove("is-visible");
    if(stage>=5) document.getElementById("world-story").classList.add("is-visible");
    else document.getElementById("world-story").classList.remove("is-visible");
    if(stage===7) {
      restoreImage();
      world.classList.remove("is-open");
      frame.style.opacity="0";
      cards.forEach(item=>item.classList.remove("is-selected"));
      selected=null;
      document.body.className=document.body.className.replace(/\bstage-\d\b/g,"").trim();
      window.scrollTo({top:0,behavior:reduced?"auto":"smooth"});
    }
  }
  cards.forEach(card=>{
    card.addEventListener("click",()=>{if(selected!==card){selectProduct(card);}});
    card.addEventListener("keydown",event=>{if(event.key==="Enter"||event.key===" "){event.preventDefault();selectProduct(card);}});
  });
  previous.addEventListener("click",()=>setStage(stage-1));
  next.addEventListener("click",()=>setStage(stage+1));
  reset.addEventListener("click",()=>{if(stage>=3)restoreImage();stage=0;selected=null;world.classList.remove("is-open");frame.style.opacity="0";flight.style.opacity="0";cards.forEach(card=>{card.classList.remove("is-selected");cardImage(card).style.opacity="";});document.body.className=document.body.className.replace(/\bstage-\d\b/g,"").trim();setStage(0);window.scrollTo({top:0,behavior:reduced?"auto":"smooth"});});
  dots.forEach(dot=>dot.addEventListener("click",()=>setStage(Number(dot.dataset.stage))));
  window.addEventListener("keydown",event=>{
    if(["ArrowRight","ArrowLeft"].includes(event.key) && !event.altKey&&!event.ctrlKey&&!event.metaKey){event.preventDefault();setStage(stage+(event.key==="ArrowLeft"?1:-1));}
    if(event.key==="Home"){event.preventDefault();reset.click();}
    if(event.key==="Escape" && stage>0){event.preventDefault();setStage(7);}
  });
  window.addEventListener("resize",()=>{if(stage>=2)updateFrame();});
  setStage(0);
})();