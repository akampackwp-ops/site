(() => {
 if(window.__chatgptAutoContinue15)return;
 window.__chatgptAutoContinue15=true;
 const D={enabled:false,triggerPhrase:"درست شد",autoMessage:"ادامه بده",maxSends:0,sentCount:0};
 let S={...D}, busy=false, timer=null, lastCandidate="", baseline="", contextClicking=false;
 const sleep=ms=>new Promise(r=>setTimeout(r,ms));
 const status=t=>chrome.storage.local.set({status:t}).catch(()=>{});

 function assistantNodes(){
  const nodes=[];
  for(const b of document.querySelectorAll('button[aria-label="Read aloud"]')){
   const n=b.closest('.group.flex.flex-col');
   if(n&&!nodes.includes(n))nodes.push(n);
  }
  return nodes;
 }
 function replyText(n){
  if(!n)return "";
  const c=n.cloneNode(true);
  c.querySelectorAll('button,[role="toolbar"],svg').forEach(x=>x.remove());
  return (c.innerText||c.textContent||"").replace(/\u00a0/g," ").trim();
 }
 function latest(){
  const a=assistantNodes(); if(!a.length)return null;
  const el=a[a.length-1]; return {el,text:replyText(el)};
 }
 function editor(){
  return document.querySelector('div.ProseMirror[role="textbox"][aria-label="Ask ChatGPT"]')
   ||document.querySelector('div.ProseMirror[contenteditable="true"]')
   ||document.querySelector('[contenteditable="true"][role="textbox"]');
 }
 function generating(){
  return !!document.querySelector('button[data-testid="stop-button"]');
 }
 async function send(text){
  const e=editor(); if(!e)throw Error("کادر نوشتن پیام پیدا نشد");
  e.focus();
  document.execCommand("selectAll",false,null);
  document.execCommand("delete",false,null);
  const ok=document.execCommand("insertText",false,text);
  if(!ok||!(e.innerText||"").includes(text)){
   e.textContent=text;
   e.dispatchEvent(new InputEvent("input",{bubbles:true,inputType:"insertText",data:text}));
  }
  await sleep(300);
  e.dispatchEvent(new KeyboardEvent("keydown",{key:"Enter",code:"Enter",keyCode:13,which:13,bubbles:true}));
  e.dispatchEvent(new KeyboardEvent("keyup",{key:"Enter",code:"Enter",keyCode:13,which:13,bubbles:true}));
  await sleep(1200);
  const current=editor();
  if(current&&(current.innerText||"").trim().includes(text)){
   const b=document.querySelector('button[data-testid="send-button"],button[aria-label="Send prompt"],button[aria-label="Send"]');
   if(b&&!b.disabled)b.click();
  }
  await sleep(900);
  const after=editor();
  if(after&&(after.innerText||"").trim().includes(text))throw Error("ارسال پیام تأیید نشد؛ متن هنوز در کادر نوشتن است");
 }
 async function sendPendingAfterNewChat(){
  const data=await chrome.storage.local.get({pendingNewChatContinue:false,pendingCreatedAt:0});
  if(!data.pendingNewChatContinue)return;
  if(Date.now()-Number(data.pendingCreatedAt)>120000){
   await chrome.storage.local.set({pendingNewChatContinue:false});
   await status("درخواست ادامه منقضی شد؛ دوباره تلاش کن");
   return;
  }
  // The built-in New chat action creates a summarized conversation. Wait for its composer.
  await status("گفتگوی جدیدِ خلاصه‌شده باز شد؛ در حال ارسال ادامه بده...");
  for(let i=0;i<40&&!editor();i++)await sleep(500);
  if(!editor())throw Error("کادر گفتگوی جدید پیدا نشد");
  await send(S.autoMessage||"ادامه بده");
  const count=Math.max(0,Number(S.sentCount)||0)+1;
  await chrome.storage.local.set({pendingNewChatContinue:false,sentCount:count,status:"ادامه گفتگو در چت جدید ارسال شد"});
 }
 async function detectContextFull(){
  if(!S.enabled||contextClicking)return;
  const banner=[...document.querySelectorAll('aside[aria-live="polite"][role="status"]')]
   .find(a=>(a.querySelector("h3")?.innerText||"").trim().toLowerCase()==="context window full");
  if(!banner)return;
  const btn=[...banner.querySelectorAll("button")].find(b=>(b.innerText||"").trim()==="New chat");
  if(!btn)return;
  const max=Math.max(0,Number(S.maxSends)||0),count=Math.max(0,Number(S.sentCount)||0);
  if(max>0&&count>=max){await status("سقف ارسال تعیین‌شده تکمیل شده است");return;}
  contextClicking=true;
  await chrome.storage.local.set({pendingNewChatContinue:true,pendingCreatedAt:Date.now(),status:"محدودیت گفتگو تشخیص داده شد؛ در حال بازکردن چت جدید..."});
  btn.click();
 }
 async function inspectReply(){
  if(!S.enabled||busy||generating())return;
  const item=latest(); if(!item||!item.text)return;
  const trigger=(S.triggerPhrase||"").trim(),text=item.text.trim();
  if(!trigger||text===baseline||text===lastCandidate||!text.includes(trigger))return;
  lastCandidate=text;
  clearTimeout(timer);
  timer=setTimeout(async()=>{
   const again=latest();
   if(!S.enabled||!again||again.text.trim()!==text||generating())return;
   const max=Math.max(0,Number(S.maxSends)||0),count=Math.max(0,Number(S.sentCount)||0);
   if(max>0&&count>=max){await status("سقف ارسال تعیین‌شده تکمیل شده است");return;}
   const key=location.href+"|"+text;
   const old=await chrome.storage.local.get({lastSentKey:""});
   if(old.lastSentKey===key)return;
   busy=true; await status("عبارت تشخیص داده شد؛ در حال ارسال...");
   try{
    await send(S.autoMessage||"ادامه بده");
    await chrome.storage.local.set({sentCount:count+1,lastSentKey:key,status:"پیام خودکار ارسال شد"});
    baseline=text;
   }catch(e){await status("خطا در ارسال: "+(e?.message||String(e)));}
   finally{busy=false;}
  },1800);
 }
 async function init(){
  S={...D,...await chrome.storage.local.get(D)};
  await sendPendingAfterNewChat().catch(async e=>{await chrome.storage.local.set({pendingNewChatContinue:false});await status("خطا در ادامه چت جدید: "+(e?.message||String(e)));});
  baseline=latest()?.text||"";
  const mo=new MutationObserver(()=>{detectContextFull();inspectReply();});
  mo.observe(document.documentElement,{subtree:true,childList:true,characterData:true,attributes:true,attributeFilter:["aria-label","data-testid","disabled"]});
  setInterval(()=>{detectContextFull();inspectReply();},700);
  chrome.storage.onChanged.addListener((changes,area)=>{
   if(area!=="local")return;
   for(const [k,v] of Object.entries(changes))S[k]=v.newValue;
   if(changes.enabled?.newValue){baseline=latest()?.text||baseline;lastCandidate="";}
   detectContextFull();inspectReply();
  });
  await status(S.enabled?"فعال؛ منتظر پاسخ جدید":"غیرفعال");
 }
 init().catch(e=>status("خطای افزونه: "+(e?.message||String(e))));
})();