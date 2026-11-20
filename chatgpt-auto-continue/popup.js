const $ = id => document.getElementById(id);
const defaults = {enabled:false,triggerPhrase:"درست شد",autoMessage:"ادامه بده",maxSends:0,sentCount:0,status:"آماده"};
async function load(){
 const s=await chrome.storage.local.get(defaults);
 $("enabled").checked=!!s.enabled;
 $("triggerPhrase").value=s.triggerPhrase??defaults.triggerPhrase;
 $("autoMessage").value=s.autoMessage??defaults.autoMessage;
 $("maxSends").value=Number(s.maxSends)||0;
 $("sentCount").textContent=Number(s.sentCount)||0;
 $("status").textContent=s.status||"آماده";
}
async function save(){
 const enabled=$("enabled").checked;
 await chrome.storage.local.set({
  enabled,triggerPhrase:$("triggerPhrase").value.trim(),
  autoMessage:$("autoMessage").value,maxSends:Math.max(0,parseInt($("maxSends").value,10)||0),
  status:enabled?"فعال؛ منتظر پاسخ جدید":"غیرفعال"
 });
 $("status").textContent=enabled?"فعال؛ منتظر پاسخ جدید":"غیرفعال";
}
$("save").addEventListener("click",save);
$("enabled").addEventListener("change",save);
chrome.storage.onChanged.addListener((c,a)=>{
 if(a!=="local")return;
 if(c.sentCount)$("sentCount").textContent=c.sentCount.newValue??0;
 if(c.status)$("status").textContent=c.status.newValue??"";
});
load();