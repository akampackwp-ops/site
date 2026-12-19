"use strict";
const MAX_RESOURCE_URLS=60;
const MAX_RESOURCE_BYTES=5*1024*1024;
const MAX_CONCURRENT_FETCHES=6;
const RESOURCE_TIMEOUT_MS=15000;
function validResourceUrl(value){
 try{const url=new URL(value);return (url.protocol==="https:"||url.protocol==="http:"||url.protocol==="file:")&&!url.username&&!url.password;}
 catch(_){return false;}
}
async function readBoundedText(response){
 if(!response.body||typeof response.body.getReader!=="function"){
  const text=await response.text();
  if(new TextEncoder().encode(text).byteLength>MAX_RESOURCE_BYTES)throw new Error("حجم منبع از حد مجاز بیشتر است.");
  return text;
 }
 const reader=response.body.getReader(),decoder=new TextDecoder();
 let bytes=0,text="";
 try{
  while(true){
   const part=await reader.read();
   if(part.done)break;
   bytes+=part.value?.byteLength||0;
   if(bytes>MAX_RESOURCE_BYTES){try{await reader.cancel();}catch(_){}throw new Error("حجم منبع از حد مجاز بیشتر است.");}
   text+=decoder.decode(part.value,{stream:true});
  }
  return text+decoder.decode();
 }finally{try{reader.releaseLock();}catch(_){}}
}
async function fetchResource(url){
 const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),RESOURCE_TIMEOUT_MS);
 try{
  const response=await fetch(url,{credentials:"omit",redirect:"follow",signal:controller.signal,cache:"no-store"});
  if(!response.ok)throw new Error("HTTP "+response.status);
  const finalUrl=response.url||url;
  if(!validResourceUrl(finalUrl))throw new Error("نشانی نهایی منبع مجاز نیست.");
  const declared=Number(response.headers.get("content-length")||0);
  if(declared>MAX_RESOURCE_BYTES)throw new Error("حجم منبع از حد مجاز بیشتر است.");
  return{url,text:await readBoundedText(response)};
 }catch(error){return{url,error:String(error?.message||error)};}
 finally{clearTimeout(timeout);}
}
chrome.runtime.onMessage.addListener((message,sender,sendResponse)=>{
 if((message?.type!=="FETCH_CSS"&&message?.type!=="FETCH_RESOURCES")||!Array.isArray(message?.urls))return;
 const urls=[...new Set(message.urls.filter(url=>typeof url==="string"&&validResourceUrl(url)))].slice(0,MAX_RESOURCE_URLS);
 const results=new Array(urls.length);let cursor=0;
 const workers=Array.from({length:Math.min(MAX_CONCURRENT_FETCHES,urls.length)},async()=>{
  while(cursor<urls.length){const index=cursor++;results[index]=await fetchResource(urls[index]);}
 });
 Promise.all(workers).then(()=>sendResponse(results)).catch(error=>sendResponse([{url:"",error:String(error?.message||error)}]));
 return true;
});
