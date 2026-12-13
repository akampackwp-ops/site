const MAX_FILE_BYTES=24*1024*1024;
const API_URL="https://api.openai.com/v1/audio/transcriptions";
function cors(origin,allowedText){
 const allowed=(allowedText||"").split(",").map(x=>x.trim()).filter(Boolean),ok=allowed.includes(origin);
 return {"Access-Control-Allow-Origin":ok?origin:"null","Access-Control-Allow-Methods":"POST, OPTIONS","Access-Control-Allow-Headers":"Content-Type","Access-Control-Max-Age":"86400","Vary":"Origin"};
}
function reply(data,status,headers){return new Response(JSON.stringify(data),{status,headers:{"Content-Type":"application/json; charset=utf-8",...headers}})}
export default {async fetch(request,env){
 const origin=request.headers.get("Origin")||"",headers=cors(origin,env.ALLOWED_ORIGINS);
 if(request.method==="OPTIONS")return new Response(null,{status:headers["Access-Control-Allow-Origin"]==="null"?403:204,headers});
 if(request.method!=="POST")return reply({error:"فقط درخواست POST پشتیبانی می‌شود."},405,headers);
 if(!env.OPENAI_API_KEY)return reply({error:"کلید سرویس روی سرور تنظیم نشده است."},503,headers);
 if(!origin||headers["Access-Control-Allow-Origin"]==="null")return reply({error:"این مبدأ اجازه استفاده از سرویس را ندارد."},403,headers);
 const length=Number(request.headers.get("Content-Length")||0);
 if(length>MAX_FILE_BYTES+1048576)return reply({error:"حجم فایل بیشتر از حد مجاز است. حداکثر ۲۴ مگابایت."},413,headers);
 try{
  const incoming=await request.formData(),file=incoming.get("file");
  if(!(file instanceof File)||!file.size)return reply({error:"فایل صوتی دریافت نشد."},400,headers);
  if(file.size>MAX_FILE_BYTES)return reply({error:"حجم فایل باید کمتر از ۲۴ مگابایت باشد."},413,headers);
  const form=new FormData();form.append("file",file,file.name||"voice.webm");form.append("model","gpt-4o-transcribe");form.append("language","fa");
  form.append("prompt","این فایل گفتار فارسی است. گفتار را دقیق و کامل به خط فارسی پیاده‌سازی کن. نشانه‌گذاری فارسی را رعایت کن. واژه‌ها، نام‌ها و اصطلاحات را تا حد امکان مطابق گفتار حفظ کن. چیزی به متن اضافه یا از آن حذف نکن.");
  form.append("response_format","json");
  const upstream=await fetch(API_URL,{method:"POST",headers:{Authorization:"Bearer "+env.OPENAI_API_KEY},body:form}),data=await upstream.json().catch(()=>({}));
  if(!upstream.ok)return reply({error:data&&data.error&&data.error.message?data.error.message:"سرویس تبدیل صدا درخواست را نپذیرفت."},upstream.status,headers);
  return reply({text:data.text||""},200,headers);
 }catch(error){return reply({error:"پردازش فایل صوتی با خطا روبه‌رو شد. دوباره تلاش کن."},500,headers)}
}};