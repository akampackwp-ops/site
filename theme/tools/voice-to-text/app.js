(() => {
const $ = id => document.getElementById(id);
const audioFile=$("audioFile"), uploadZone=$("uploadZone"), recordButton=$("recordButton"), stopButton=$("stopButton"), transcribeButton=$("transcribeButton"), transcript=$("transcript"), resultStatus=$("resultStatus"), audioPreview=$("audioPreview");
const MAX_BYTES=24*1024*1024;
let selectedFile=null, mediaRecorder=null, chunks=[], recordingStream=null, startedAt=0, timerInterval=null, toastTimer=null;
const faDigits=value=>String(value).replace(/\d/g,d=>"۰۱۲۳۴۵۶۷۸۹"[Number(d)]);
function toast(message){const el=$("toast");el.textContent=message;el.classList.add("show");clearTimeout(toastTimer);toastTimer=setTimeout(()=>el.classList.remove("show"),2800)}
function sizeText(bytes){return bytes<1048576?Math.max(1,Math.round(bytes/1024))+" کیلوبایت":(bytes/1048576).toFixed(1)+" مگابایت"}
function setFile(file){
 if(!file)return;
 if(!file.type.startsWith("audio/")&&!/\.(mp3|wav|m4a|ogg|webm|mp4|mpeg|mpga|flac)$/i.test(file.name)){toast("این فرمت صوتی پشتیبانی نمی‌شه.");return}
 if(file.size>MAX_BYTES){toast("حجم فایل باید کمتر از ۲۴ مگابایت باشه.");return}
 selectedFile=file;$("fileName").textContent=file.name;$("fileSize").textContent=sizeText(file.size);$("filePreview").hidden=false;uploadZone.hidden=true;
 if(audioPreview.src)URL.revokeObjectURL(audioPreview.src);audioPreview.src=URL.createObjectURL(file);transcribeButton.disabled=false;$("recordTitle").textContent="فایل صوتی آماده پردازشه";$("recordHint").textContent="برای تبدیل، دکمه پایین رو بزن."
}
function clearFile(){selectedFile=null;audioFile.value="";$("filePreview").hidden=true;uploadZone.hidden=false;audioPreview.pause();if(audioPreview.src)URL.revokeObjectURL(audioPreview.src);audioPreview.removeAttribute("src");transcribeButton.disabled=true}
audioFile.addEventListener("change",e=>setFile(e.target.files&&e.target.files[0]));$("removeFile").addEventListener("click",clearFile);
["dragenter","dragover"].forEach(type=>uploadZone.addEventListener(type,e=>{e.preventDefault();uploadZone.classList.add("dragging")}));
["dragleave","drop"].forEach(type=>uploadZone.addEventListener(type,e=>{e.preventDefault();uploadZone.classList.remove("dragging")}));
uploadZone.addEventListener("drop",e=>setFile(e.dataTransfer&&e.dataTransfer.files[0]));
function stopTimer(){clearInterval(timerInterval);timerInterval=null}
function updateTimer(){const seconds=Math.floor((Date.now()-startedAt)/1000);$("recordTime").textContent=faDigits(String(Math.floor(seconds/60)).padStart(2,"0")+":"+String(seconds%60).padStart(2,"0"))}
recordButton.addEventListener("click",async()=>{
 if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia||!window.MediaRecorder){toast("ضبط صدا در این مرورگر پشتیبانی نمی‌شه. از انتخاب فایل استفاده کن.");return}
 try{
  recordingStream=await navigator.mediaDevices.getUserMedia({audio:{echoCancellation:true,noiseSuppression:true,autoGainControl:true}});
  const types=["audio/webm;codecs=opus","audio/webm","audio/mp4","audio/ogg;codecs=opus"],mime=types.find(type=>MediaRecorder.isTypeSupported(type));
  mediaRecorder=mime?new MediaRecorder(recordingStream,{mimeType:mime}):new MediaRecorder(recordingStream);chunks=[];
  mediaRecorder.addEventListener("dataavailable",e=>{if(e.data&&e.data.size)chunks.push(e.data)});
  mediaRecorder.addEventListener("stop",()=>{
   const type=mediaRecorder.mimeType||"audio/webm",ext=type.includes("mp4")?"m4a":type.includes("ogg")?"ogg":"webm",blob=new Blob(chunks,{type});
   const file=new File([blob], "voice-"+Date.now()+"."+ext,{type});
   recordingStream&&recordingStream.getTracks().forEach(track=>track.stop());recordingStream=null;stopTimer();$("recordState").classList.remove("recording");$("recordState").innerHTML="<i></i> ضبط پایان یافت";$("recordTitle").textContent="صدات ضبط شد";$("recordHint").textContent="فایل آماده تبدیل به متنه.";recordButton.disabled=false;stopButton.disabled=true;setFile(file)
  });
  clearFile();mediaRecorder.start(500);startedAt=Date.now();updateTimer();timerInterval=setInterval(updateTimer,500);$("recordState").classList.add("recording");$("recordState").innerHTML="<i></i> در حال ضبط";$("recordTitle").textContent="دارم صدات رو ضبط می‌کنم...";$("recordHint").textContent="برای پایان ضبط، دکمه توقف رو بزن.";recordButton.disabled=true;stopButton.disabled=false
 }catch(error){toast(error&&error.name==="NotAllowedError"?"اجازه دسترسی به میکروفون داده نشد.":"میکروفون در دسترس نیست.")}
});
stopButton.addEventListener("click",()=>{if(mediaRecorder&&mediaRecorder.state!=="inactive")mediaRecorder.stop()});
function busy(state){document.body.classList.toggle("is-busy",state);transcribeButton.disabled=state||!selectedFile;transcribeButton.querySelector("span").textContent=state?"در حال تبدیل صدا...":"تبدیل صدا به متن";transcribeButton.querySelector("b").textContent=state?"…":"←"}
transcribeButton.addEventListener("click",async()=>{
 if(!selectedFile)return;const endpoint=$("workerUrl").value.trim().replace(/\/$/,"");
 if(!endpoint){toast("اول آدرس سرویس تبدیل رو وارد و ذخیره کن.");$("workerUrl").focus();return}
 if(!/^https:\/\//i.test(endpoint)){toast("آدرس سرویس باید با https شروع بشه.");return}
 busy(true);$("resultTag").textContent="در حال پردازش";resultStatus.hidden=false;resultStatus.innerHTML="<div class='empty-graphic'><span>…</span></div><strong>در حال تبدیل صدا به متن</strong><p>بسته به طول ویس ممکنه کمی زمان ببره. صفحه رو نبند.</p>";transcript.hidden=true;
 try{
  const body=new FormData();body.append("file",selectedFile,selectedFile.name);const response=await fetch(endpoint,{method:"POST",body}),payload=await response.json().catch(()=>({}));
  if(!response.ok)throw new Error(payload.error||"خطای سرویس ("+response.status+")");if(!payload.text||!payload.text.trim())throw new Error("متنی از فایل صوتی تشخیص داده نشد.");
  transcript.value=payload.text.trim();transcript.hidden=false;resultStatus.hidden=true;$("resultTag").textContent="تبدیل انجام شد";updateWordCount();toast("تبدیل صدا با موفقیت انجام شد.")
 }catch(error){resultStatus.hidden=false;resultStatus.innerHTML="<div class='empty-graphic'><span>!</span></div><strong>تبدیل انجام نشد</strong><p></p>";resultStatus.querySelector("p").textContent=error.message||"ارتباط با سرویس برقرار نشد.";$("resultTag").textContent="خطا";toast(error.message||"خطا در تبدیل صدا")}
 finally{busy(false)}
});
function updateWordCount(){const count=transcript.value.trim()?transcript.value.trim().split(/\s+/).length:0;$("wordCount").textContent=faDigits(count)+" کلمه";const has=Boolean(transcript.value.trim());$("copyButton").disabled=!has;$("downloadButton").disabled=!has}
transcript.addEventListener("input",updateWordCount);
$("copyButton").addEventListener("click",async()=>{try{await navigator.clipboard.writeText(transcript.value);toast("متن کپی شد.")}catch{transcript.select();document.execCommand("copy");toast("متن کپی شد.")}});
$("downloadButton").addEventListener("click",()=>{const blob=new Blob(["\uFEFF",transcript.value],{type:"text/plain;charset=utf-8"}),url=URL.createObjectURL(blob),a=document.createElement("a");a.href=url;a.download="persian-transcription.txt";a.click();URL.revokeObjectURL(url)});
$("saveUrl").addEventListener("click",()=>{const value=$("workerUrl").value.trim().replace(/\/$/,"");if(value&&!/^https:\/\//i.test(value)){toast("آدرس باید با https شروع بشه.");return}localStorage.setItem("akamVoiceWorkerUrl",value);$("connectionHint").textContent=value?"آدرس سرویس در این مرورگر ذخیره شد.":"آدرس سرویس پاک شد.";toast(value?"آدرس سرویس ذخیره شد.":"آدرس سرویس پاک شد.")});
$("workerUrl").value=localStorage.getItem("akamVoiceWorkerUrl")||"";
if(location.protocol!=="https:"&&location.hostname!=="localhost")$("connectionHint").textContent="برای دسترسی به میکروفون، صفحه باید روی HTTPS باز بشه.";
})();