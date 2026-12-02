(() => {
  const cards=[...document.querySelectorAll(".product-card")];
  const frame=document.getElementById("story-frame");
  const flight=document.getElementById("image-flight");
  const world=document.getElementById("product-world");
  const visual=document.getElementById("world-visual");
  const title=document.getElementById("world-title");
  const kicker=document.getElementById("world-kicker");
  const description=document.getElementById("world-description");
  const number=document.getElementById("world-number");
  const stageName=document.getElementById("stage-name");
  const stageCount=document.getElementById("stage-count");
  const dots=[...document.querySelectorAll(".stage-dot")];
  const previous=document.getElementById("prev-stage");
  const next=document.getElementById("next-stage");
  const reset=document.getElementById("reset-stage");
  const names=[
    "انتخاب محصول",
    "قاب دور کارت شکل می‌گیرد",
    "قاب از مرز کارت عبور می‌کند",
    "محصول‌ها یکی‌یکی از صحنه خارج می‌شوند",
    "مکث سفید میان دو صحنه",
    "صحنه محصول از پایین شکل می‌گیرد",
    "عنوان و معرفی همراه تصویر می‌آیند",
    "لایه‌های داستان محصول نمایان می‌شوند",
    "مسیر بازگشت آغاز می‌شود",
    "بازگشت به نقطه شروع کامل می‌شود"
  ];
  const products={
    poly:{title:"فیلم پلی‌اتیلن",kicker:"POLY FILM / 01",description:"راهکاری برای پوشش و بسته‌بندی محصولات با امکان انتخاب رنگ و قابلیت چاپ متناسب با سفارش."},
    clear:{title:"فیلم استرچ شفاف",kicker:"CLEAR STRETCH / 02",description:"برای مهار و تثبیت بار روی پالت؛ با ویژگی‌های کشسانی و ساختار چندلایه."},
    color:{title:"فیلم استرچ رنگی",kicker:"COLOR STRETCH / 03",description:"پوشش رنگی برای بسته‌بندی، تفکیک و شناسایی محموله‌ها در فرایند انبارداری."},
    shrink:{title:"فیلم شیرینک",kicker:"SHRINK FILM / 04",description:"فیلم حرارتی برای ایجاد پوششی پیرامون محصولات با مشخصاتی متناسب با نوع کالا و دستگاه."}
  };
  const reduced=matchMedia("(prefers-reduced-motion: reduce)").matches;
  let selected=null,stage=0,movingImage=null,imageOrigin=null,flightDirection="",returnFallback=null,flightToken=0;

  function cardImage(card){return card.querySelector(".card-image img");}
  function setRect(element,rect){
    Object.assign(element.style,{top:rect.top+"px",left:rect.left+"px",width:rect.width+"px",height:rect.height+"px"});
  }
  function stopFlightAtCurrentPosition(){
    const rect=flight.getBoundingClientRect();
    flight.style.transition="none";
    setRect(flight,rect);
    flight.offsetWidth;
    flight.style.transition="";
    if(flightDirection==="back" && movingImage){
      flight.removeEventListener("transitionend",finishReturn);
    }
  }
  function putImageBackNow(){
    if(!movingImage || !imageOrigin)return;
    flightToken++;
    if(returnFallback!==null){clearTimeout(returnFallback);returnFallback=null;}
    imageOrigin.parent.insertBefore(movingImage,imageOrigin.next);
    movingImage.style.cssText="";
    movingImage=null;
    imageOrigin=null;
    flightDirection="";
    flight.style.opacity="0";
    flight.replaceChildren();
    flight.removeEventListener("transitionend",finishReturn);
  }
  function finishReturn(event){
    if(event && (event.target!==flight || event.propertyName!=="height"))return;
    if(flightDirection!=="back")return;
    putImageBackNow();
  }
  function moveImageToWorld(){
    if(!selected || (movingImage && flightDirection==="out"))return;
    flightToken++;
    if(returnFallback!==null){clearTimeout(returnFallback);returnFallback=null;}
    if(!movingImage){
      const image=cardImage(selected);
      const start=image.getBoundingClientRect();
      imageOrigin={parent:image.parentElement,next:image.nextSibling};
      movingImage=image;
      setRect(flight,start);
      flight.replaceChildren(image);
      image.style.width="100%";
      image.style.height="100%";
      image.style.objectFit="contain";
      image.style.maxWidth="none";
      flight.style.opacity="1";
    }else{
      stopFlightAtCurrentPosition();
      flight.removeEventListener("transitionend",finishReturn);
    }
    flightDirection="out";
    const token=flightToken;
    const target=visual.getBoundingClientRect();
    requestAnimationFrame(()=>requestAnimationFrame(()=>{if(token===flightToken && flightDirection==="out")setRect(flight,visual.getBoundingClientRect());}));
    if(reduced)setRect(flight,target);
  }
  function restoreImage(){
    if(!movingImage || !imageOrigin || flightDirection==="back")return;
    if(returnFallback!==null){clearTimeout(returnFallback);returnFallback=null;}
    flightToken++;
    const token=flightToken;
    stopFlightAtCurrentPosition();
    flightDirection="back";
    const target=imageOrigin.parent.getBoundingClientRect();
    requestAnimationFrame(()=>requestAnimationFrame(()=>{if(token===flightToken && flightDirection==="back")setRect(flight,target);}));
    flight.addEventListener("transitionend",finishReturn);
    if(reduced)finishReturn();
    else returnFallback=setTimeout(()=>{if(token===flightToken)finishReturn();},1600);
  }
  function selectProduct(card){
    if(selected && selected!==card && movingImage)restoreImage();
    selected=card;
    cards.forEach(item=>item.classList.toggle("is-selected",item===card));
    const data=products[card.dataset.product];
    title.textContent=data.title;
    kicker.textContent=data.kicker;
    description.textContent=data.description;
    number.textContent=String(cards.indexOf(card)+1).padStart(2,"0")+" — 04";
    if(stage===0)setStage(1);
  }
  function activateCard(card){
    if(stage===9 || (selected && selected!==card && stage>0))reset.click();
    if(selected!==card || stage===0)selectProduct(card);
  }
  function updateFrame(){
    if(!selected)return;
    const card=selected.getBoundingClientRect();
    const full={top:16,left:16,width:innerWidth-32,height:innerHeight-32};
    let target=card;
    if(stage===2){
      const p=.58;
      target={top:card.top+(full.top-card.top)*p,left:card.left+(full.left-card.left)*p,width:card.width+(full.width-card.width)*p,height:card.height+(full.height-card.height)*p};
    }else if(stage>=3)target=full;
    setRect(frame,target);
    frame.style.opacity=stage>=1 && stage<=8?"1":"0";
  }
  function setStage(value){
    const old=stage;
    stage=Math.max(0,Math.min(9,value));
    if(stage>0 && !selected){
      selected=cards[0];
      cards[0].classList.add("is-selected");
      const data=products[cards[0].dataset.product];
      title.textContent=data.title;kicker.textContent=data.kicker;description.textContent=data.description;
      number.textContent="01 — 04";
    }
    document.body.className=document.body.className.replace(/\bstage-\d+\b/g,"").trim();
    if(stage>0)document.body.classList.add("stage-"+stage);
    stageName.textContent=String(stage+1).padStart(2,"0")+" · "+names[stage];
    document.querySelector(".stage-console").setAttribute("aria-label","کنترل انیمیشن؛ "+names[stage]);
    stageCount.textContent=String(stage+1).padStart(2,"0")+" / 10";
    dots.forEach((dot,index)=>{dot.classList.toggle("active",index===stage);if(index===stage)dot.setAttribute("aria-current","step");else dot.removeAttribute("aria-current");});
    previous.disabled=stage===0;
    next.disabled=stage===9;
    next.textContent=stage===9?"پایان مسیر":"مرحله بعد ←";

    if(stage>=1 && stage<=8)updateFrame();
    else frame.style.opacity="0";

    if(stage>=5 && stage<=8){
      world.classList.add("is-open");
      if(stage===5 && old!==5){world.scrollTop=0;requestAnimationFrame(()=>world.scrollIntoView({behavior:reduced?"auto":"smooth",block:"start"}));}
    }else world.classList.remove("is-open");

    if(stage>=5 && stage<=7)moveImageToWorld();
    else if(stage===0 || stage===1 || stage===2 || stage===3 || stage===4 || stage===8 || stage===9)restoreImage();
    if(movingImage)flight.style.opacity="1";
    else flight.style.opacity="0";

    document.getElementById("world-copy").classList.toggle("is-visible",stage>=6 && stage<=7);
    document.getElementById("world-story").classList.toggle("is-visible",stage===7);

    if(stage===8){
      document.getElementById("world-copy").classList.remove("is-visible");
      document.getElementById("world-story").classList.remove("is-visible");
    }
    if(stage===9){
      frame.style.opacity="0";
      cards.forEach(card=>card.classList.remove("is-selected"));
    }
    if(old===9 && stage<9 && selected){
      selected.classList.add("is-selected");
      updateFrame();
    }
  }

  cards.forEach(card=>{
    card.addEventListener("click",()=>activateCard(card));
    card.addEventListener("keydown",event=>{
      if(event.key==="Enter" || event.key===" "){event.preventDefault();activateCard(card);}
    });
  });
  previous.addEventListener("click",()=>setStage(stage-1));
  next.addEventListener("click",()=>setStage(stage+1));
  reset.addEventListener("click",()=>{
    if(movingImage)putImageBackNow();
    world.scrollTop=0;
    stage=0;selected=null;
    world.classList.remove("is-open");
    frame.style.opacity="0";
    cards.forEach(card=>card.classList.remove("is-selected"));
    document.body.className=document.body.className.replace(/\bstage-\d+\b/g,"").trim();
    setStage(0);
    window.scrollTo({top:0,behavior:reduced?"auto":"smooth"});
  });
  dots.forEach(dot=>dot.addEventListener("click",()=>setStage(Number(dot.dataset.stage))));
  window.addEventListener("keydown",event=>{
    const target=event.target;
    if(target && (target.isContentEditable || /INPUT|TEXTAREA|SELECT/.test(target.tagName)))return;
    if(["ArrowRight","ArrowLeft"].includes(event.key) && !event.altKey&&!event.ctrlKey&&!event.metaKey){
      event.preventDefault();setStage(stage+(event.key==="ArrowLeft"?1:-1));
    }
    if(event.key==="Home"){event.preventDefault();reset.click();}
    if(event.key==="Escape" && stage>0){event.preventDefault();setStage(9);}
  });
  window.addEventListener("resize",()=>{
    if(stage>=1 && stage<=8)updateFrame();
    if(!movingImage)return;
    const target=flightDirection==="back" && imageOrigin?imageOrigin.parent.getBoundingClientRect():visual.getBoundingClientRect();
    setRect(flight,target);
  });
  document.body.classList.add("gallery-ready");
  setStage(0);
})();