"use strict";
const DB_NAME="site-code-analyzer",DB_STORE="settings";
const button=document.getElementById("save"),clearButton=document.getElementById("clear"),status=document.getElementById("status");
const pageMode=new URLSearchParams(location.search).get("mode");
if(pageMode==="clear"){button.hidden=true;clearButton.hidden=false;status.textContent="فقط پوشه‌های گزارش قبلی (report-*) در مقصد انتخاب‌شده حذف می‌شوند؛ سایر فایل‌ها و پوشه‌ها باقی می‌مانند.";}
function openDb(){return new Promise((resolve,reject)=>{const req=indexedDB.open(DB_NAME,1);req.onupgradeneeded=()=>{if(!req.result.objectStoreNames.contains(DB_STORE))req.result.createObjectStore(DB_STORE);};req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error);});}
async function readValue(key){const db=await openDb();const value=await new Promise((resolve,reject)=>{const tx=db.transaction(DB_STORE,"readonly"),req=tx.objectStore(DB_STORE).get(key);req.onsuccess=()=>resolve(req.result||null);req.onerror=()=>reject(req.error);});db.close();return value;}
async function writeValues(values){const db=await openDb();await new Promise((resolve,reject)=>{const tx=db.transaction(DB_STORE,"readwrite"),store=tx.objectStore(DB_STORE);for(const [key,value] of Object.entries(values))store.put(value,key);tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);});db.close();}
async function uniqueReportFolderName(handle,base){for(let index=0;index<1000;index++){const candidate=index?base+"-"+(index+1):base;try{await handle.getDirectoryHandle(candidate);}catch(error){if(error?.name==="NotFoundError")return candidate;if(error?.name==="TypeMismatchError")continue;throw error;}}throw new Error("برای گزارش، نام پوشه یکتای قابل‌استفاده پیدا نشد.");}
async function saveReport(){button.disabled=true;try{
 const mode=new URLSearchParams(location.search).get("mode");
 let handle=await readValue("report-folder");
 if(!handle||mode==="choose"){if(!window.showDirectoryPicker)throw new Error("این نسخه Chrome از انتخاب پوشه پشتیبانی نمی‌کند.");handle=await window.showDirectoryPicker({id:"site-code-reports",mode:"readwrite"});}
 let permission=await handle.queryPermission({mode:"readwrite"});if(permission!=="granted")permission=await handle.requestPermission({mode:"readwrite"});
 if(permission!=="granted")throw new Error("اجازه نوشتن در پوشه داده نشد.");
 await writeValues({"report-folder":handle});
 if(mode==="choose"){status.textContent="پوشه گزارش با موفقیت انتخاب شد.\nپوشه مقصد: "+handle.name+"\nاکنون به پنل تحلیل برگردید و پس از اجرای تحلیل، «ذخیره گزارش در پوشه» را بزنید.";button.textContent="پوشه انتخاب شد";return;}
 const pack=await readValue("pending-report");if(!pack||!Array.isArray(pack.files)||!pack.files.length)throw new Error("گزارشی برای ذخیره پیدا نشد؛ ابتدا تحلیل را اجرا کنید.");
 const folderBase=pack.folderName||("report-"+String(pack.stamp||new Date().toISOString()).replace(/[-:.]/g,"").replace("T","-"));
 const folderName=await uniqueReportFolderName(handle,folderBase);
 const dir=await handle.getDirectoryHandle(folderName,{create:true});
 for(const [name,content] of pack.files){const file=await dir.getFileHandle(name,{create:true}),writer=await file.createWritable();await writer.write(new Blob([content],{type:"text/plain;charset=utf-8"}));await writer.close();}
 await writeValues({"pending-report":null});
 status.textContent="گزارش با موفقیت ذخیره شد.\nپوشه مقصد: "+handle.name+"\nپوشه گزارش: "+folderName+"\nتعداد فایل‌ها: "+pack.files.length;
 button.textContent="گزارش ذخیره شد";
 }catch(error){status.textContent="ذخیره گزارش انجام نشد: "+(error?.message||String(error));button.disabled=false;}}
async function clearPreviousReports(){
 clearButton.disabled=true;
 try{
  if(!window.confirm("تمام پوشه‌های گزارش قبلی با نام report-* در پوشه مقصد حذف شوند؟ این کار قابل بازگشت نیست."))return;
  const handle=await readValue("report-folder");
  if(!handle)throw new Error("پوشه مقصد تنظیم نشده است؛ ابتدا از پنل افزونه «تنظیم پوشه مقصد» را انجام دهید.");
  let permission=await handle.queryPermission({mode:"readwrite"});
  if(permission!=="granted")permission=await handle.requestPermission({mode:"readwrite"});
  if(permission!=="granted")throw new Error("اجازه حذف از پوشه مقصد داده نشد.");
  const reportFolders=[],failures=[];
  for await(const [name,entry] of handle.entries()){
   if(name.startsWith("report-")&&entry.kind==="directory")reportFolders.push(name);
  }
  let removed=0;
  for(const name of reportFolders){
   try{await handle.removeEntry(name,{recursive:true});removed++;}
   catch(error){failures.push(name+": "+(error?.message||String(error)));}
  }
  status.textContent="پاک‌سازی گزارش‌ها انجام شد.\nتعداد پوشه‌های حذف‌شده: "+removed+(failures.length?"\nموارد حذف‌نشده:\n"+failures.join("\n"):"");
 }catch(error){status.textContent="پاک‌سازی انجام نشد: "+(error?.message||String(error));}
 finally{clearButton.disabled=false;}
}
button.addEventListener("click",saveReport);
clearButton.addEventListener("click",clearPreviousReports);
