/* Keep each original page in its own document so its CSS cannot leak into other collections. */
(function(){
  const frames=document.querySelectorAll(".c2-frame");
  function prepare(frame){
    try{
      const doc=frame.contentDocument;
      if(!doc||!doc.documentElement)return;
      if(!doc.getElementById("c2-frame-isolation")){
        const style=doc.createElement("style");
        style.id="c2-frame-isolation";
        style.textContent="html,body{height:auto!important;min-height:0!important}header.header{display:none!important}.header-spacer{display:none!important}";
        doc.head.appendChild(style);
      }
      const resize=()=>{const body=doc.body,root=doc.documentElement;const height=Math.max(body.scrollHeight,body.offsetHeight,root.scrollHeight,root.offsetHeight);frame.style.height=(height+2)+"px";};
      resize();
      if(doc.fonts&&doc.fonts.ready)doc.fonts.ready.then(resize);
      if(doc.defaultView.ResizeObserver&&!frame._c2Observer){
        frame._c2Observer=new doc.defaultView.ResizeObserver(resize);
        frame._c2Observer.observe(doc.body);
      }
      doc.defaultView.addEventListener("load",resize);
      frame.contentWindow.addEventListener("resize",resize);
      frame._c2Resize=resize;
      setTimeout(resize,300);
      setTimeout(resize,1000);
    }catch(error){frame.style.height="1200px";}
  }
  frames.forEach(frame=>{
    frame.addEventListener("load",()=>prepare(frame));
    if(frame.contentDocument&&frame.contentDocument.readyState==="complete")prepare(frame);
  });
  document.querySelectorAll(".c2-header .nav a").forEach(link=>{
    link.addEventListener("click",()=>{
      const nav=document.querySelector(".c2-header .nav");
      nav&&nav.classList.remove("active");
      document.body.classList.remove("menu-open");
    });
  });
})();