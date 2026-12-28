(() => {
'use strict';
const form=document.querySelector('form');
if(!form)return;
const source=form.querySelector('[name="source_json"]');
const keyword=form.querySelector('[name="seo_keyword"]');
const seoTitle=form.querySelector('[name="seo_title"]');
const description=form.querySelector('[name="seo_description"]');
const titleInput=form.querySelector('[name="title"]');
const contentType=form.querySelector('[name="content_type"]')?.value||'page';
const htmlSource=form.querySelector('[data-html-source]');
const codeModeActive=()=>!!(htmlSource&&!htmlSource.closest('[hidden]'));
let publicId=form.querySelector('[name="public_id"]')?.value||'';
const csrf=form.querySelector('[name="csrf"]')?.value||'';
const slugInput=form.querySelector('[name="slug"]');
const excerptInput=form.querySelector('[name="excerpt"]');
const initialState={source:source?.value||'',title:titleInput?.value||'',slug:slugInput?.value||'',excerpt:excerptInput?.value||'',keyword:keyword?.value||'',seoTitle:seoTitle?.value||'',description:description?.value||''};
let latestReport=null;
const pageMode=contentType==='page';
const panel=document.querySelector('.page-seo-popover')||document.querySelector('.seo-fields');
if(!panel||!source||!keyword||!seoTitle||!description)return;
const digits=n=>String(n).replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
const normalize=s=>String(s||'').normalize('NFKC').toLocaleLowerCase('fa').replace(/[\u0640\u064b-\u065f\u0670]/g,'').replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[\u200c\s]+/g,' ').trim();
const words=s=>(String(s||'').match(/[\p{L}\p{N}]+/gu)||[]);
const findingsHost=panel.querySelector('[data-seo-findings]')||(()=>{const n=document.createElement('div');n.className='seo-findings';n.dataset.seoFindings='';panel.append(n);return n;})();
const scoreNode=panel.querySelector('[data-seo-score]');
const readNode=panel.querySelector('[data-readability-score]');
const progress=panel.querySelector('[data-seo-progress]');
const hint=panel.querySelector('[data-seo-hint]');
const status=panel.querySelector('[data-seo-status]');
const parseHtml=(html,bag)=>{
 if(typeof html!=='string'||!/<[a-z][\s\S]*>/i.test(html))return;
 const doc=new DOMParser().parseFromString('<!doctype html><html><body>'+html+'</body></html>','text/html');
 doc.querySelectorAll('script,style,noscript,template,[data-builder-ui]').forEach(n=>n.remove());
 bag.text.push(doc.body.textContent||'');
 doc.querySelectorAll('h1,h2,h3,h4,h5,h6').forEach(n=>bag.headings.push({level:Number(n.tagName.slice(1)),text:(n.textContent||'').trim()}));
 doc.querySelectorAll('p,li').forEach(n=>{const t=(n.textContent||'').trim();if(t)bag.paragraphs.push(t);});
 doc.querySelectorAll('img').forEach(n=>bag.images.push({src:n.getAttribute('src')||'',alt:n.getAttribute('alt')||'',decorative:n.hasAttribute('alt')&&n.getAttribute('alt')===''}));
 doc.querySelectorAll('a[href]').forEach(n=>bag.links.push({url:n.getAttribute('href')||'',text:(n.textContent||'').trim(),target:n.getAttribute('target')||'',rel:n.getAttribute('rel')||''}));
};
const extract=()=>{
 const bag={text:[],headings:[],paragraphs:[],images:[],links:[]};
 if(pageMode){
  let pageData={};
  try{pageData=JSON.parse(source.value||'{}');}catch(_){}
  const seenImages=new Set();
  const addPageImage=(url,alt,featured=false,decorative=false)=>{
   const src=String(url||'').trim();
   if(!src)return;
   const identity=src+'\\0'+String(alt||'')+'\\0'+(featured?'1':'0');
   if(seenImages.has(identity))return;
   seenImages.add(identity);
   bag.images.push({src,alt:String(alt||''),decorative:!!decorative,featured:!!featured});
  };
  const collectPageImages=(node,key='',depth=0)=>{
   if(depth>24||node===null||node===undefined)return;
   if(typeof node==='string'){
    if(/<\s*img\b/i.test(node)){
     const before=bag.images.length;
     parseHtml(node,bag);
     const parsedImages=bag.images.splice(before);
     parsedImages.forEach(img=>addPageImage(img.src,img.alt,false,img.decorative));
    }
    return;
   }
   if(typeof node!=='object')return;
   if(Array.isArray(node)){node.forEach(item=>collectPageImages(item,key,depth+1));return;}
   if(key==='featured_image'&&typeof node.url==='string'){
    addPageImage(node.url,node.alt_text||node.alt||'',true,false);
   }
   const imageUrl=typeof node.image_url==='string'?node.image_url:(typeof node.src==='string'?node.src:(typeof node.file_url==='string'?node.file_url:(key==='image'&&typeof node.url==='string'?node.url:'')));
   if(imageUrl){
    const alt=node.image_alt??node.alt_text??node.alt??'';
    const decorative=node.decorative===true||node.role==='presentation'||node.aria_hidden===true;
    addPageImage(imageUrl,alt,false,decorative);
   }
   if(typeof node.image==='string'){
    const alt=node.image_alt??node.alt_text??node.alt??'';
    const decorative=node.decorative===true||node.role==='presentation'||node.aria_hidden===true;
    addPageImage(node.image,alt,false,decorative);
   }
   Object.entries(node).forEach(([childKey,child])=>{
    if(['src','image_url','file_url','image_alt','alt_text','alt'].includes(childKey))return;
    if(childKey==='image'&&typeof child!=='object')return;
    if(key==='featured_image'&&childKey==='url')return;
    collectPageImages(child,childKey,depth+1);
   });
  };
  collectPageImages(pageData);
  return bag;
 }
 const codeEditor=form.querySelector('[data-html-source]');
 const activeCodeEditor=!!(codeEditor&&!codeEditor.closest('[hidden]'));
 if(activeCodeEditor&&codeEditor.value.trim())parseHtml(codeEditor.value,bag);
 let data={};
 try{data=JSON.parse(source.value||'{}');}catch(_){}
 const visit=(value,key='')=>{
  if(typeof value==='string'){
   if(/<\s*(?:h[1-6]|p|img|a|div|section|figure|li|ul|ol)\b/i.test(value)){parseHtml(value,bag);return;}
   if(/^(html|markup|raw_html|custom_html)$/i.test(key)){parseHtml(value,bag);return;}
   if(/^(heading|eyebrow|body|content|text|paragraph|description|excerpt|title|caption|label)$/i.test(key)){if(value.trim())bag.text.push(value);if(key==='heading'||key==='title')bag.headings.push({level:2,text:value.trim()});if(key==='body'||key==='text'||key==='paragraph')bag.paragraphs.push(value.trim());return;}
   if(/^(image_url|src|image|file_url|video_poster)$/i.test(key)){if(value.trim())bag.images.push({src:value,alt:'',decorative:false});return;}
   if(/^(href|link|url|permalink|link_url)$/i.test(key)){if(value.trim())bag.links.push({url:value,text:'',target:'',rel:''});return;}
   if(/^(alt|image_alt|alt_text)$/i.test(key)){return;}
   if(/<\s*(?:h[1-6]|p|img|a)\b/i.test(value)){parseHtml(value,bag);return;}
   return;
  }
  if(Array.isArray(value)){value.forEach(item=>visit(item,key));return;}
  if(value&&typeof value==='object'){
   const imageSrc=typeof value.image_url==='string'?value.image_url:(typeof value.src==='string'?value.src:'');
   if(imageSrc){bag.images.push({src:imageSrc,alt:String(value.image_alt??value.alt_text??value.alt??''),decorative:(Object.prototype.hasOwnProperty.call(value,'image_alt')||Object.prototype.hasOwnProperty.call(value,'alt_text')||Object.prototype.hasOwnProperty.call(value,'alt'))&&String(value.image_alt??value.alt_text??value.alt??'').trim()==='' });}
   const linkUrl=typeof value.href==='string'?value.href:(typeof value.link_url==='string'?value.link_url:(typeof value.permalink==='string'?value.permalink:(typeof value.url==='string'?value.url:(typeof value.link==='string'?value.link:''))));
   if(linkUrl){bag.links.push({url:linkUrl,text:String(value.link_text??value.anchor_text??value.label??value.text??''),target:String(value.target??''),rel:String(value.rel??'')});}
   Object.entries(value).forEach(([childKey,child])=>{
    if(['image_url','src','image','file_url','image_alt','alt_text','alt','href','link','url','link_url','permalink','link_text','anchor_text','target','rel'].includes(childKey))return;
    visit(child,childKey);
   });
  }
 };
 if(!activeCodeEditor)visit(data,typeof data==='string'?'content':'');
 const frame=activeCodeEditor?null:document.querySelector('[data-unified-preview-frame]');
 try{
  const doc=frame?.contentDocument;
  if(doc?.body&&doc.body.innerText.trim().length>0){
   const clone=doc.body.cloneNode(true);
   clone.querySelectorAll('[data-builder-ui],script,style,noscript').forEach(n=>n.remove());
   bag.text=[clone.innerText||clone.textContent||''];
   bag.headings=Array.from(clone.querySelectorAll('h1,h2,h3,h4,h5,h6')).map(n=>({level:Number(n.tagName.slice(1)),text:(n.textContent||'').trim()}));
   bag.paragraphs=Array.from(clone.querySelectorAll('p,li')).map(n=>(n.textContent||'').trim()).filter(Boolean);
   const featuredImages=bag.images.filter(img=>img.featured);
   const previewImages=Array.from(clone.querySelectorAll('img')).map(n=>({src:n.getAttribute('src')||'',alt:n.getAttribute('alt')||'',decorative:n.hasAttribute('alt')&&n.getAttribute('alt')===''}));
   const featuredKeys=new Set(featuredImages.map(img=>String(img.src||'').trim()+'\\0'+String(img.alt||'').trim()));
   bag.images=featuredImages.concat(previewImages.filter(img=>!featuredKeys.has(String(img.src||'').trim()+'\\0'+String(img.alt||'').trim())));
   bag.links=Array.from(clone.querySelectorAll('a[href]')).map(n=>({url:n.getAttribute('href')||'',text:(n.textContent||'').trim(),target:n.getAttribute('target')||'',rel:n.getAttribute('rel')||''}));
  }
 }catch(_){}
 if(!bag.headings.some(h=>h.level===1)&&titleInput?.value.trim())bag.headings.unshift({level:1,text:titleInput.value.trim()});
 return bag;
};
const evaluate=()=>{
 const bag=extract(),body=bag.text.join(' '),bodyWords=words(body),kw=keyword.value.trim(),needle=normalize(kw),normalizedBody=normalize(body);
 const title=titleInput?.value.trim()||'',metaTitle=seoTitle.value.trim(),metaDesc=description.value.trim();
 const checks=[];
 const add=(ok,severity,code,issue,details)=>checks.push({ok,severity,code,issue,details});
 add(!!kw,'high','keyword_missing','کلمه کلیدی اصلی تعیین نشده است.','یک عبارت مشخص و مرتبط با هدف جست‌وجوی این محتوا انتخاب کنید.');
 add(!!metaTitle,'high','seo_title_missing','عنوان سئو خالی است.','عنوان یکتا و توصیفی برای نتایج جست‌وجو بنویسید.');
 add(metaTitle.length>=30&&metaTitle.length<=60,'medium','seo_title_length','طول عنوان سئو خارج از محدوده پیشنهادی است.','طول مناسب معمولاً حدود ۳۰ تا ۶۰ نویسه است.');
 add(!!metaDesc,'high','meta_description_missing','توضیح متا نوشته نشده است.','توضیحی روشن و ترغیب‌کننده درباره محتوای همین صفحه بنویسید.');
 add(metaDesc.length>=120&&metaDesc.length<=160,'medium','meta_description_length','طول توضیح متا مناسب نیست.','توضیح متا را معمولاً در محدوده ۱۲۰ تا ۱۶۰ نویسه نگه دارید.');
 const topicWords=value=>words(normalize(value).replace(/[-_]+/g,' ')).filter(word=>word.length>1&&!['برای','های','از','در','با','به','و','the','and','for','with','of','in','on','to','a','an'].includes(word));
 const scriptFamily=value=>{const tokens=topicWords(value);if(!tokens.length)return 'none';const persian=tokens.filter(word=>/[\u0600-\u06ff]/.test(word)).length;return persian===tokens.length?'fa':persian===0?'latin':'mixed';};
 const sharedTopic=(left,right)=>{const a=topicWords(left),b=topicWords(right);if(!a.length||!b.length)return null;const sa=scriptFamily(left),sb=scriptFamily(right);if(sa==='mixed'||sb==='mixed'||sa!==sb)return null;return a.some(word=>b.includes(word));};
 const titleTokens=topicWords(title),seoTitleTokens=topicWords(metaTitle);
 const titleRelation=sharedTopic(title,metaTitle);
 const titleAligned=pageMode?(titleRelation===null?titleTokens.length>0&&seoTitleTokens.length>0:titleRelation):(!!title&&!!metaTitle&&normalize(metaTitle).includes(normalize(title).slice(0,Math.min(18,normalize(title).length))));
 add(titleAligned,'low','title_alignment','عنوان سئو با نام برگه هم‌راستایی موضوعی کافی ندارد.','عنوان‌ها لازم نیست یکسان باشند؛ یک یا چند واژه معنادار مشترک یا ارتباط موضوعی روشن داشته باشند.');
 if(pageMode){
  const slug=form.querySelector('[name="slug"]')?.value.trim()||'';
  const slugRelation=sharedTopic(slug,kw);
  add(!slug||slugRelation===null||slugRelation,'low','slug_alignment','آدرس برگه با موضوع کلمه کلیدی اصلی هم‌راستا نیست.','آدرس را کوتاه و خوانا نگه دارید و در صورت امکان یک واژه معنادار از موضوع اصلی را در آن بیاورید. اگر زبان آدرس و کلمه کلیدی متفاوت است، تطبیق واژه‌ای قابل اتکا نیست و هشدار صادر نمی‌شود.');
  const keywordPageTitleRelation=sharedTopic(kw,title);
  add(!kw||!title||keywordPageTitleRelation===null||keywordPageTitleRelation,'low','keyword_page_title_alignment','نام برگه و کلمه کلیدی اصلی هم‌راستایی موضوعی کافی ندارند.','نام برگه باید موضوع اصلی را روشن کند؛ لازم نیست دقیقاً با کلمه کلیدی یکسان باشد.');
  const keywordTitleRelation=sharedTopic(kw,metaTitle);
  add(!kw||!metaTitle||keywordTitleRelation===null||keywordTitleRelation,'low','keyword_seo_title_alignment','کلمه کلیدی اصلی در عنوان سئو بازتاب موضوعی ندارد.','عنوان سئو باید موضوع کلمه کلیدی را به‌شکل طبیعی منتقل کند؛ لازم نیست عبارت دقیقاً تکرار شود.');
  const keywordMetaRelation=sharedTopic(kw,metaDesc);
  add(!kw||!metaDesc||keywordMetaRelation===null||keywordMetaRelation,'low','keyword_meta_alignment','توضیح متا با موضوع کلمه کلیدی اصلی هم‌راستا نیست.','توضیح متا باید به‌روشنی همان موضوع و هدف صفحه را توصیف کند.');
  const featuredImage=bag.images.find(img=>img.featured);
  const nonFeaturedMissingAlt=pageMode?bag.images.filter(img=>!img.featured&&!img.alt.trim()&&!img.decorative).length:0;
  if(pageMode)add(nonFeaturedMissingAlt===0,'medium','page_image_alt_missing','برای '+nonFeaturedMissingAlt+' تصویر محتوای برگه متن جایگزین مناسب ثبت نشده است.','برای تصاویر معنادار داخل برگه نیز Alt توصیفی ثبت کنید؛ تصاویر تزئینیِ مشخص‌شده از این بررسی مستثنا هستند.');
  // Keep the editor score consistent with the dashboard and translation gate:
  // a page without a featured image cannot be marked as fully SEO-ready.
  add(!!featuredImage,'medium','featured_image_missing','تصویر شاخص برای این برگه ثبت نشده است.','برای تکمیل ارزیابی سئو و آماده‌بودن ترجمه، یک تصویر شاخص معتبر انتخاب کنید.');
  if(featuredImage){
   const featuredAlt=String(featuredImage.alt||'').trim();
   add(!!featuredAlt,'medium','featured_image_alt_missing','متن جایگزین تصویر شاخص خالی است.','اگر تصویر شاخص اطلاعاتی و معنادار است، محتوای قابل‌مشاهده آن را کوتاه و دقیق توصیف کنید. برای تصویر تزئینی یا صرفاً هویتی، Alt خالی می‌تواند درست باشد.');
   if(featuredAlt){
    const brandOnlyAlt=/^(لوگو|آرم|logo|brand)(\s|$)/i.test(normalize(featuredAlt));
    if(!brandOnlyAlt){
     const altRelations=[title,kw,metaTitle].filter(Boolean).map(value=>sharedTopic(featuredAlt,value)).filter(value=>value!==null);
     const altTopicAligned=altRelations.length===0||altRelations.some(Boolean);
     add(altTopicAligned,'low','featured_image_alt_alignment','Alt تصویر شاخص با موضوع برگه هم‌راستایی واژگانی روشنی ندارد.','Alt باید خود تصویر را توصیف کند؛ اگر تصویر موضوع اصلی برگه را نمایش می‌دهد، یک واژه معنادار مشترک با نام برگه یا کلمه کلیدی بیاورید. از تکرار مصنوعی کلمه کلیدی خودداری کنید.');
    }
    add(featuredAlt.length>=10&&featuredAlt.length<=200,'low','featured_image_alt_quality','طول Alt تصویر شاخص خارج از محدوده پیشنهادی است.','برای تصویر معنادار، توضیحی کوتاه و روشن بنویسید؛ کمتر از ۱۰ یا بیشتر از ۲۰۰ نویسه معمولاً مناسب نیست.');
    const normalizedAlt=normalize(featuredAlt);
    const genericAlt=/^(تصویر|عکس|image|picture|photo|img)(\s*(محصول|صفحه|برگه|[0-9۰-۹]+)?)?$/i.test(normalizedAlt)||/\.(jpe?g|png|webp|gif|svg)$/i.test(featuredAlt)||/^(img|dsc|image)[-_ ]?\d+/i.test(featuredAlt);
    add(!genericAlt,'low','featured_image_alt_generic','Alt تصویر شاخص بیش از حد کلی یا شبیه نام فایل است.','به‌جای عباراتی مانند «تصویر محصول» یا نام فایل، آنچه واقعاً در تصویر دیده می‌شود را توصیف کنید.');
    const redundantAlt=/^(تصویر|عکس|image|picture)\s+(از|of)\s+/i.test(normalizedAlt);
    add(!redundantAlt,'low','featured_image_alt_redundant','Alt تصویر شاخص با عبارت زائد شروع شده است.','عبارت‌هایی مانند «تصویرِ» یا «عکسِ» را حذف کنید و مستقیماً خود تصویر را توصیف کنید.');
    const normalizedKeyword=normalize(kw);
    const keywordOccurrences=normalizedKeyword?normalize(featuredAlt).split(normalizedKeyword).length-1:0;
    add(keywordOccurrences<=2,'low','featured_image_alt_stuffing','کلمه کلیدی بیش از حد در Alt تصویر شاخص تکرار شده است.','کلمه کلیدی را فقط وقتی بیاورید که تصویر واقعاً آن را نمایش می‌دهد؛ تکرار چندباره آن لازم نیست.');
   }
  }
 }else{
 add(bodyWords.length>=(contentType==='article'?300:150),'low','content_length','متن اصلی کوتاه است.','محتوا را فقط در صورت نیاز کاربر و با اطلاعات مفید و اختصاصی کامل‌تر کنید.');
 add(bag.headings.filter(h=>h.level===1).length===1,'medium','h1_count','ساختار H1 باید دقیقاً یک عنوان اصلی داشته باشد.','یک H1 روشن و مرتبط با موضوع صفحه در نظر بگیرید.');
 add(bag.headings.some(h=>h.level===2),'low','h2_missing','عنوان میانی H2 پیدا نشد.','برای بخش‌های اصلی از تیترهای H2 استفاده کنید.');
 const h1=bag.headings.find(h=>h.level===1)?.text||title;
 add(!needle||normalize(h1).includes(needle)||normalize(title).includes(needle),'medium','keyword_heading','کلمه کلیدی در عنوان اصلی دیده نمی‌شود.','در صورت طبیعی‌بودن، عبارت کلیدی را در H1 بیاورید.');
 add(!needle||normalize(metaTitle).includes(needle),'medium','keyword_seo_title','کلمه کلیدی در عنوان سئو وجود ندارد.','در صورت طبیعی‌بودن، عبارت کلیدی اصلی را در عنوان سئو قرار دهید.');
 add(!needle||normalize(metaDesc).includes(needle),'low','keyword_meta_description','کلمه کلیدی در توضیح متا وجود ندارد.','عبارت کلیدی را به‌شکل روان در توضیح متا استفاده کنید.');
 add(!needle||normalizedBody.includes(needle),'high','keyword_body','کلمه کلیدی در متن اصلی پیدا نشد.','عبارت کلیدی را طبیعی و متناسب با موضوع در متن استفاده کنید.');
 const firstParagraph=normalize(bag.paragraphs[0]||'');
 add(!needle||firstParagraph.includes(needle),'low','keyword_intro','کلمه کلیدی در پاراگراف آغازین دیده نمی‌شود.','در صورت تناسب، موضوع اصلی را در ابتدای متن روشن کنید.');
 const paragraphsWithKeyword=needle?bag.paragraphs.filter(p=>normalize(p).includes(needle)).length:0;
 add(!needle||bodyWords.length<300||paragraphsWithKeyword>=2,'low','keyword_distribution','توزیع کلمه کلیدی در متن یکنواخت نیست.','عبارت کلیدی را فقط در یک بخش انباشته نکنید؛ در بخش‌های مرتبط و طبیعی پخش کنید.');
 const tokenCount=bodyWords.length;
 const keywordCount=needle?((normalizedBody.match(new RegExp(needle.replace(/[.*+?^${}()|[\]\\]/g,'\\$&'),'g'))||[]).length):0;
 const density=tokenCount?keywordCount*Math.max(1,words(needle).length)/Math.max(1,tokenCount)*100:0;
 add(!needle||(density>=0.5&&density<=2.5),'medium','keyword_density','تراکم کلمه کلیدی از محدوده پیشنهادی خارج است.','از تکرار مصنوعی پرهیز کنید؛ عبارت و هم‌معنی‌های طبیعی را به‌کار ببرید. تراکم فعلی: '+density.toFixed(2)+'٪.');
 add(!needle||bag.headings.some(h=>normalize(h.text).includes(needle)),'low','keyword_subheading','کلمه کلیدی در تیترهای فرعی دیده نمی‌شود.','در صورت تناسب، یکی از H2ها را با موضوع کلیدی هماهنگ کنید.');
 add(bag.images.length>0,'low','image_missing','تصویری در محتوای اصلی پیدا نشد.','در صورت کمک به درک مطلب، تصویر مرتبط و بهینه اضافه کنید.');
 const missingAlt=bag.images.filter(img=>!img.alt.trim()&&!img.decorative).length;
 add(missingAlt===0,'medium','image_alt_missing','برای '+missingAlt+' تصویر متن جایگزین مناسب ثبت نشده است.','برای تصاویر معنادار Alt توصیفی بنویسید؛ تصویر تزئینی می‌تواند Alt خالی داشته باشد.');
 const keywordAltCount=needle?bag.images.filter(img=>normalize(img.alt).includes(needle)).length:0;
 add(!needle||bag.images.length===0||keywordAltCount>0,'low','keyword_image_alt','عبارت کلیدی در متن جایگزین تصاویر دیده نمی‌شود.','اگر تصویر واقعاً موضوع کلیدی را نمایش می‌دهد، Alt توصیفی و طبیعی برای آن بنویسید.');
 add(bag.links.length>0,'low','links_missing','هیچ لینکی در محتوا پیدا نشد.','در صورت ارتباط واقعی، به منابع معتبر یا صفحات مرتبط داخلی لینک دهید.');
 const internal=bag.links.filter(l=>{try{
  const baseUrl=new URL(form.dataset.siteUrl||location.href,location.href);
  const linkUrl=new URL(l.url,baseUrl);
  return linkUrl.origin===baseUrl.origin;
 }catch(_){return false;}});
 add(internal.length>0,'medium','internal_links_missing','لینک داخلی در محتوا پیدا نشد.','به یک یا چند صفحه مرتبط موجود در سایت لینک دهید.');
 const emptyLinks=bag.links.filter(l=>!l.url.trim()||!l.text.trim()).length;
 add(emptyLinks===0,'medium','link_text_missing','لینک بدون مقصد یا متن قابل‌فهم وجود دارد.','برای هر لینک مقصد معتبر و متن پیوند توصیفی تعیین کنید.');
 const unsafeBlank=bag.links.filter(l=>l.target==='_blank'&&!/\bnoopener\b/i.test(l.rel)).length;
 add(unsafeBlank===0,'low','external_link_rel','برخی لینک‌های بازشونده در زبانه جدید rel=noopener ندارند.','برای target=_blank از rel="noopener" استفاده کنید.');
 const sentenceTexts=bag.paragraphs.join(' ').split(/[.!؟?؛\n]+/).map(s=>s.trim()).filter(Boolean);
 const sentences=sentenceTexts.map(s=>words(s).length).filter(Boolean);
 const avg=sentences.length?sentences.reduce((a,b)=>a+b,0)/sentences.length:0;
 const long=sentences.filter(n=>n>25).length;
 const longParagraphs=bag.paragraphs.filter(p=>words(p).length>150).length;
 add(long===0,'low','sentence_length','تعداد جمله‌های طولانی زیاد است.','جمله‌های بسیار طولانی را به چند جمله کوتاه‌تر و روشن‌تر تقسیم کنید.');
 add(longParagraphs===0,'low','paragraph_length','برخی بندهای متن بیش از اندازه طولانی هستند.','بندهای طولانی را با تیترهای فرعی و پاراگراف‌های کوتاه‌تر تقسیم کنید.');
 const transitionWords=['همچنین','بنابراین','در نتیجه','با این حال','از سوی دیگر','برای مثال','برای نمونه','در نهایت','به همین دلیل','علاوه بر این','از این رو'];
 const transitionRate=sentenceTexts.length?sentenceTexts.filter(sentence=>transitionWords.some(word=>normalize(sentence).includes(normalize(word)))).length/sentenceTexts.length:0;
 add(sentences.length<5||transitionRate>=0.1,'low','transition_words','ارتباط بین جمله‌ها می‌تواند روان‌تر باشد.','در صورت نیاز از واژه‌های پیونددهنده طبیعی مانند «همچنین»، «بنابراین» و «با این حال» استفاده کنید.');
 }
 const readability=pageMode?100:Math.max(0,Math.min(100,bodyWords.length?(30+(bodyWords.length>=100?20:bodyWords.length>=40?12:5)+(avg>=8&&avg<=20?30:avg<=25?18:8)+(long<=Math.max(1,sentences.length*.2)?20:8)):0));
 if(pageMode){const readabilityCard=panel.querySelector('.seo-score-card.readability');if(readabilityCard)readabilityCard.hidden=true;}
 const failed=checks.filter(c=>!c.ok);
 const score=Math.max(0,Math.round(checks.reduce((sum,c)=>sum+(c.ok?1:0),0)/checks.length*100));
 const scoreTone=value=>value<55?'is-score-bad':value<75?'is-score-medium':'is-score-good';
 const scoreCard=scoreNode?.closest('.seo-score-card');
 const readabilityCard=readNode?.closest('.seo-score-card');
 if(scoreCard)scoreCard.classList.remove('is-score-bad','is-score-medium','is-score-good'),scoreCard.classList.add(scoreTone(score));
 if(readabilityCard)readabilityCard.classList.remove('is-score-bad','is-score-medium','is-score-good'),readabilityCard.classList.add(scoreTone(readability));
 if(scoreNode)scoreNode.textContent=digits(score);
 if(readNode)readNode.textContent=digits(readability);
 if(progress)progress.style.width=score+'%';
 const level=score<35?'ضعیف':score<55?'نیازمند بهبود':score<75?'متوسط':score<90?'خوب':'عالی';
 if(status){status.textContent=level;status.className='seo-status '+(score<35?'is-weak':score<55?'is-bad':score<75?'is-medium':score<90?'is-good':'is-excellent');}
 if(hint)hint.textContent=pageMode?(failed.length?failed.length+' مورد در تنظیمات سئو و تصاویر برگه نیازمند بررسی است.':'تنظیمات سئو و تصاویر برگه بررسی شدند؛ محتوای صفحه‌ساز در امتیاز دخالت ندارد.'):(failed.length?failed.length+' مورد نیازمند بررسی است؛ امتیاز بر اساس معیارهای قابل‌اندازه‌گیری همین محتوا محاسبه شده است.':'معیارهای قابل‌اندازه‌گیری بررسی شدند؛ کیفیت نهایی محتوا همچنان به نیت جست‌وجو و دقت اطلاعات وابسته است.');
 findingsHost.replaceChildren();
 if(!pageMode){const summary=document.createElement('p');summary.className='seo-findings-summary';summary.textContent='متن: '+digits(bodyWords.length)+' واژه · تصویر: '+digits(bag.images.length)+' · لینک: '+digits(bag.links.length)+' · لینک داخلی: '+digits(internal.length)+' · تکرار عبارت کلیدی: '+digits(keywordCount)+' ('+density.toFixed(2)+'٪)';findingsHost.append(summary);}
 const list=document.createElement('ul');list.className='seo-findings-list';
 checks.filter(item=>!item.ok).forEach(item=>{
  const row=document.createElement('li');
  row.className='seo-finding '+(item.ok?'is-good':'is-'+item.severity);
  const dot=document.createElement('span');dot.className='seo-finding-dot';dot.setAttribute('aria-hidden','true');
  const copy=document.createElement('div');copy.className='seo-finding-copy';
  const strong=document.createElement('strong');strong.textContent=item.issue;
  copy.append(strong);
  if(!item.ok){const detail=document.createElement('p');detail.textContent=item.details;copy.append(detail);}
  row.append(dot,copy);list.append(row);
 });
 findingsHost.append(list);
 const missingAltCount=bag.images.filter(img=>!img.alt.trim()&&!img.decorative).length;
 return {score,readability,keyword:kw,source_metadata:{title:titleInput?.value||'',slug:slugInput?.value||'',excerpt:excerptInput?.value||'',seo_title:seoTitle.value||'',seo_description:description.value||'',seo_keyword:keyword.value||''},word_count:pageMode?null:bodyWords.length,keyword_count:pageMode?null:keywordCount,keyword_density:pageMode?null:Number(density.toFixed(3)),image_count:bag.images.length,featured_image:pageMode&&bag.images.some(img=>img.featured),missing_alt_count:missingAltCount,link_count:pageMode?null:bag.links.length,findings:failed.map(({ok,...item})=>item)};
};
let lastFingerprint='';
const saveStatus=document.createElement('p');saveStatus.className='seo-findings-summary';saveStatus.setAttribute('role','status');
let saving=false,lastSavedFingerprint='';
const save=async()=>{
 if(saving)return;
 if(!publicId){saveStatus.textContent='ابتدا محتوا را ذخیره کنید تا شناسه آن ایجاد شود.';return;}
 const changed=(source?.value||'')!==initialState.source||(titleInput?.value||'')!==initialState.title||(slugInput?.value||'')!==initialState.slug||(excerptInput?.value||'')!==initialState.excerpt||keyword.value!==initialState.keyword||seoTitle.value!==initialState.seoTitle||description.value!==initialState.description||codeModeActive();
 if(codeModeActive()){saveStatus.textContent='برای ثبت تحلیل HTML، ابتدا به حالت دیداری برگردید و تغییرات را ذخیره کنید.';return;}
 if(changed){saveStatus.textContent='تغییرات ذخیره‌نشده وجود دارد؛ پس از ذخیره، گزارش به‌طور خودکار ثبت می‌شود.';return;}
 if(!latestReport){saveStatus.textContent='ابتدا تحلیل را اجرا کنید.';return;}
 if(lastFingerprint===lastSavedFingerprint){saveStatus.textContent='گزارش سئو به‌روز است.';return;}
 const expectedHash=form.querySelector('[name="expected_hash"]')?.value||'';
 if(!/^[a-f0-9]{64}$/i.test(expectedHash)){saveStatus.textContent='نسخه محتوای ذخیره‌شده معتبر نیست.';return;}
 const reportToSave=latestReport;
 let saved=false;
 saving=true;saveStatus.textContent='در حال بروزرسانی خودکار گزارش سئو…';
 try{
  const body=new URLSearchParams({csrf,content_id:publicId,source_sha256:expectedHash,report:JSON.stringify({...reportToSave,source_sha256:expectedHash})});
  const response=await fetch(new URL('seo-audit-save.php',location.href),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8','Accept':'application/json'},body});
  const result=await response.json();
  if(!response.ok||result.status!=='saved')throw new Error(result.message||'ثبت گزارش انجام نشد.');
  lastSavedFingerprint=JSON.stringify(reportToSave);saved=true;
  saveStatus.textContent='گزارش این محتوا در مدیریت سئو به‌روز شد.';
 }catch(error){saveStatus.textContent=error instanceof Error?error.message:'ثبت گزارش سئو ناموفق بود.';}
 finally{
  saving=false;
  const stillChanged=(source?.value||'')!==initialState.source||(titleInput?.value||'')!==initialState.title||(slugInput?.value||'')!==initialState.slug||(excerptInput?.value||'')!==initialState.excerpt||keyword.value!==initialState.keyword||seoTitle.value!==initialState.seoTitle||description.value!==initialState.description||codeModeActive();
  if(saved&&!stillChanged&&lastFingerprint!==lastSavedFingerprint)save();
 }
};

const run=()=>{try{
 const report=evaluate();latestReport=report;lastFingerprint=JSON.stringify(report);
 findingsHost.append(saveStatus);
 const changed=(source?.value||'')!==initialState.source||(titleInput?.value||'')!==initialState.title||(slugInput?.value||'')!==initialState.slug||(excerptInput?.value||'')!==initialState.excerpt||keyword.value!==initialState.keyword||seoTitle.value!==initialState.seoTitle||description.value!==initialState.description||codeModeActive();
 if(lastFingerprint!==lastSavedFingerprint&&!changed&&publicId&&!saving)save();
 else if(!saving){saveStatus.textContent=changed?'پس از ذخیره تغییرات، گزارش به‌طور خودکار ثبت می‌شود.':'';}
 }catch(error){if(hint)hint.textContent='تحلیل محتوا انجام نشد؛ ساختار منبع را بررسی کنید.';}};
document.addEventListener('cms:content-saved',event=>{
 const detail=event.detail||{};
 if(typeof detail.publicId==='string')publicId=detail.publicId;
 if(typeof detail.sourceJson==='string')source.value=detail.sourceJson;
 initialState.source=source?.value||'';
 initialState.title=titleInput?.value||'';
 initialState.slug=slugInput?.value||'';
 initialState.excerpt=excerptInput?.value||'';
 initialState.keyword=keyword?.value||'';
 initialState.seoTitle=seoTitle?.value||'';
 initialState.description=description?.value||'';
 lastSavedFingerprint='';
 run();
});
[ keyword,seoTitle,description,titleInput,slugInput,excerptInput,source,form.querySelector('[data-html-source]')].filter(Boolean).forEach(el=>el?.addEventListener('input',run));
document.querySelector('[data-mode-code]')?.addEventListener('click',run);
document.querySelector('[data-mode-visual]')?.addEventListener('click',run);
const frame=document.querySelector('[data-unified-preview-frame]');
if(frame){frame.addEventListener('load',run);try{const observer=new MutationObserver(run);observer.observe(frame,{attributes:true,childList:true,subtree:true});}catch(_){}}
run();
window.addEventListener('focus',run);
})();