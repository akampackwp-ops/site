"""Build a local, offline visual review gallery for reference and brand images."""
from __future__ import annotations

import html
import json
import os
from pathlib import Path
from urllib.parse import quote

IMAGE_EXTENSIONS = {".jpg", ".jpeg", ".png", ".webp", ".avif", ".gif", ".svg"}

CSS = """*{box-sizing:border-box}body{margin:0;background:#f4f5f7;color:#20242a;font:15px/1.6 system-ui,sans-serif}main{max-width:1440px;margin:auto;padding:28px}h1{margin:0 0 8px}h2{margin:34px 0 14px}.intro,.muted{color:#68717d}.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:16px}.item{background:#fff;border:1px solid #e1e4e8;border-radius:9px;overflow:hidden;min-width:0}.preview{height:190px;background:#e9edf1;display:flex;align-items:center;justify-content:center}.preview img{width:100%;height:100%;object-fit:contain}.meta{padding:12px}.name{font-weight:650;overflow-wrap:anywhere}.facts{font-size:12px;color:#68717d;margin-top:5px}.empty{padding:18px;background:#fff;border-radius:8px}.tag{display:inline-block;background:#eef1f5;border-radius:4px;padding:2px 6px;margin:3px 3px 0 0;font-size:11px}@media(max-width:600px){main{padding:16px}.grid{grid-template-columns:repeat(2,minmax(0,1fr))}.preview{height:135px}}"""

def _files(root: Path):
    if not root.is_dir():
        return []
    result = []
    for current, dirs, names in os.walk(root, followlinks=False):
        dirs[:] = sorted(d for d in dirs if d not in {".git", "node_modules", "__pycache__"} and not (Path(current) / d).is_symlink())
        for name in sorted(names):
            path = Path(current) / name
            if path.is_file() and not path.is_symlink() and path.suffix.lower() in IMAGE_EXTENSIONS:
                result.append(path)
    return result

def _item(path: Path, root: Path, output_dir: Path, kind: str, metadata_fn):
    relative = path.relative_to(root).as_posix()
    href = os.path.relpath(path, output_dir).replace(os.sep, "/")
    href = "/".join(quote(part) for part in href.split("/"))
    metadata = metadata_fn(path)
    dimensions = "dimensions unavailable"
    if metadata.get("width") and metadata.get("height"):
        dimensions = f'{metadata["width"]} × {metadata["height"]} · {metadata["aspect_ratio"]}:1'
    return {
        "kind": kind, "path": relative, "href": href, "format": metadata.get("format"),
        "width": metadata.get("width"), "height": metadata.get("height"),
        "aspect_ratio": metadata.get("aspect_ratio"), "orientation": metadata.get("orientation"),
        "dimensions_label": dimensions, "warning": metadata.get("warning"),
    }


REVIEW_CSS = """*{box-sizing:border-box}body{margin:0;background:#f3f5f7;color:#20242a;font:14px/1.6 system-ui,sans-serif}main{max-width:1500px;margin:auto;padding:24px}header{display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin-bottom:20px}.actions{display:flex;gap:8px;flex-wrap:wrap}button,.file-label{border:1px solid #cbd1d8;background:#fff;padding:9px 13px;border-radius:7px;cursor:pointer;color:inherit;font:inherit}.primary{background:#202a36;color:#fff;border-color:#202a36}.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:14px}.card{background:#fff;border:1px solid #dfe3e8;border-radius:9px;overflow:hidden}.preview{height:190px;background:#e8ebef;display:flex;align-items:center;justify-content:center}.preview img{width:100%;height:100%;object-fit:contain}.body{padding:13px}.path{font-weight:650;overflow-wrap:anywhere}.kind,.hint{font-size:12px;color:#68717d}.fields{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:12px}.fields label{display:grid;gap:3px;font-size:12px;color:#505a66}.fields input,.fields select,.fields textarea{min-width:0;width:100%;border:1px solid #cbd1d8;border-radius:5px;padding:7px;font:inherit;color:#20242a;background:white}.fields textarea{grid-column:1/-1;min-height:55px}.full{grid-column:1/-1}.status{font-size:12px;margin:8px 0}.pixel-analysis{font-size:11px;color:#596574;background:#f5f7f9;padding:8px;border-radius:6px;margin-top:10px}.spatial-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:3px;margin-top:8px;max-width:220px}.spatial-cell{aspect-ratio:1;border:1px solid rgba(40,50,60,.12);border-radius:3px;display:flex;align-items:center;justify-content:center;font-size:9px;color:#26313d}.spatial-note{font-size:10px;color:#68717d;margin-top:5px}.vision-tools{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:10px}.vision-prompt{font-size:12px;padding:7px 10px;border:1px solid #aeb8c4;border-radius:5px;background:#fff;cursor:pointer}.vision-notes{min-height:100px}.swatches{display:flex;gap:5px;margin-top:6px}.swatch{width:25px;height:25px;border:1px solid #cbd1d8;border-radius:4px}.hidden{display:none}@media(max-width:600px){main{padding:12px}.grid{grid-template-columns:1fr}.preview{height:170px}}"""
REVIEW_JS = """(function(){
const data=JSON.parse(document.getElementById('visual-data').textContent);
const root=document.getElementById('cards'),status=document.getElementById('status'),entries={};
const fields=['composition','whitespace','density','palette','typography','shape','imagery','mood','preferred_for','avoid'];
const labels={composition:'Composition',whitespace:'Whitespace',density:'Density',palette:'Palette',typography:'Typography',shape:'Geometry',imagery:'Image treatment',mood:'Mood',preferred_for:'Suitable for',avoid:'Avoid'};
function pixelAnalysis(img){
try{
const canvas=document.createElement('canvas'),size=64;canvas.width=size;canvas.height=size;
const ctx=canvas.getContext('2d',{willReadFrequently:true});ctx.drawImage(img,0,0,size,size);
const pixels=ctx.getImageData(0,0,size,size).data,bins={},lums=[],sats=[];let r=0,g=0,b=0,warm=0,cool=0,edges=0,prev=[];
for(let y=0;y<size;y++){for(let x=0;x<size;x++){const i=(y*size+x)*4,R=pixels[i],G=pixels[i+1],B=pixels[i+2],max=Math.max(R,G,B),min=Math.min(R,G,B),lum=.2126*R+.7152*G+.0722*B,sat=max?((max-min)/max):0;
r+=R;g+=G;b+=B;lums.push(lum);sats.push(sat);if(R>B*1.12)warm++;else if(B>R*1.12)cool++;
const key=[R>>4,G>>4,B>>4].join('-');bins[key]=(bins[key]||0)+1;
if(x>0){const p=(y*size+x-1)*4;if(Math.abs(R-pixels[p])+Math.abs(G-pixels[p+1])+Math.abs(B-pixels[p+2])>110)edges++}
if(y>0){const p=((y-1)*size+x)*4;if(Math.abs(R-pixels[p])+Math.abs(G-pixels[p+1])+Math.abs(B-pixels[p+2])>110)edges++}
}}
const n=size*size,mean=lums.reduce((a,v)=>a+v,0)/n,variance=lums.reduce((a,v)=>a+(v-mean)*(v-mean),0)/n;
const dominant=Object.entries(bins).sort((a,b)=>b[1]-a[1]).slice(0,5).map(([key,count])=>({rgb:key.split('-').map(v=>Number(v)*16+8),share:Number((count/n).toFixed(3))}));
const gridSize=4,cellSize=size/gridSize,cells=Array.from({length:gridSize*gridSize},()=>({count:0,lum:0,edges:0}));
for(let y=0;y<size;y++){for(let x=0;x<size;x++){const i=(y*size+x)*4,R=pixels[i],G=pixels[i+1],B=pixels[i+2],lum=.2126*R+.7152*G+.0722*B,cx=Math.floor(x/cellSize),cy=Math.floor(y/cellSize),cell=cells[cy*gridSize+cx];cell.count++;cell.lum+=lum;
if(x<size-1){const j=i+4;if(Math.abs(R-pixels[j])+Math.abs(G-pixels[j+1])+Math.abs(B-pixels[j+2])>110)cell.edges++}
if(y<size-1){const j=i+size*4;if(Math.abs(R-pixels[j])+Math.abs(G-pixels[j+1])+Math.abs(B-pixels[j+2])>110)cell.edges++}
}}
const spatialGrid=cells.map(cell=>({mean_luminance:Number((cell.lum/cell.count).toFixed(1)),edge_change_share:Number((cell.edges/(cell.count*2)).toFixed(3))}));
const edgeValues=spatialGrid.map(cell=>cell.edge_change_share),edgeMean=edgeValues.reduce((a,v)=>a+v,0)/edgeValues.length,edgeSpread=Math.sqrt(edgeValues.reduce((a,v)=>a+(v-edgeMean)*(v-edgeMean),0)/edgeValues.length);
return {method:'browser_canvas_sample_64x64',sampled_pixels:n,average_rgb:[Math.round(r/n),Math.round(g/n),Math.round(b/n)],average_luminance:Number(mean.toFixed(1)),luminance_stddev:Number(Math.sqrt(variance).toFixed(1)),average_saturation:Number((sats.reduce((a,v)=>a+v,0)/n).toFixed(3)),warm_pixel_share:Number((warm/n).toFixed(3)),cool_pixel_share:Number((cool/n).toFixed(3)),edge_change_share:Number((edges/(2*n)).toFixed(3)),dominant_color_buckets:dominant,spatial_analysis:{method:'4x4 regional luminance and edge heuristic',grid_size:gridSize,cells:spatialGrid,edge_density_spread:Number(edgeSpread.toFixed(3)),limitation:'Regional contrast/edge distribution only; not object, subject, whitespace, or semantic segmentation.'}};
}catch(err){return {unavailable:true,reason:String(err&&err.message||err)}}}
function el(tag,attrs={},value){const n=document.createElement(tag);Object.entries(attrs).forEach(([k,v])=>n.setAttribute(k,v));if(value!==undefined)n.textContent=value;return n}
function render(){root.replaceChildren();(data.items||[]).forEach(item=>{
const key=item.kind+':'+item.path,e=entries[key]||(entries[key]={kind:item.kind,path:item.path,rating:null,confidence:'',notes:'',avoid:[]});
const card=el('article',{class:'card'}),preview=el('div',{class:'preview'}),img=el('img',{src:item.href,alt:item.path,loading:'lazy'});preview.append(img);card.append(preview);
const body=el('div',{class:'body'});body.append(el('div',{class:'path'},item.path),el('div',{class:'kind'},item.kind==='references'?'Design reference':'Actual brand image'));
const analysisBox=el('div',{class:'pixel-analysis'},'Pixel analysis: waiting for image decode…');body.append(analysisBox);
img.addEventListener('error',()=>{analysisBox.textContent='Image unavailable: check the file path, format, or browser decoding support.';e.image_load_error=true},{once:true});
img.addEventListener('load',()=>{e.image_load_error=false;const metrics=pixelAnalysis(img);e.pixel_analysis=metrics;analysisBox.textContent=metrics.unavailable?'Pixel analysis unavailable: '+metrics.reason:'Pixel sample · mean RGB '+metrics.average_rgb.join(', ')+' · brightness '+metrics.average_luminance+'/255 · contrast spread '+metrics.luminance_stddev+' · saturation '+metrics.average_saturation+' · warm '+Math.round(metrics.warm_pixel_share*100)+'% · cool '+Math.round(metrics.cool_pixel_share*100)+'%';
if(metrics.spatial_analysis){e.spatial_analysis=metrics.spatial_analysis;const spatial=el('div',{class:'spatial-grid','aria-label':'4 by 4 regional contrast map'});metrics.spatial_analysis.cells.forEach((cell,index)=>{const intensity=Math.min(1,cell.edge_change_share*8),tile=el('div',{class:'spatial-cell',title:'Cell '+(index+1)+' · luminance '+cell.mean_luminance+' · edge share '+cell.edge_change_share},Math.round(cell.edge_change_share*100)+'%');tile.style.background='rgba(55,85,115,'+(0.08+intensity*0.55)+')';spatial.append(tile)});analysisBox.append(el('div',{class:'spatial-note'},'4×4 regional contrast map · heuristic only; not subject or whitespace detection.'),spatial)}
if(metrics.dominant_color_buckets){const swatches=el('div',{class:'swatches'});metrics.dominant_color_buckets.forEach(color=>{const rgb=color.rgb.join(',');const sw=el('span',{class:'swatch',title:'RGB '+rgb+' · '+Math.round(color.share*100)+'%'});sw.style.background='rgb('+rgb+')';swatches.append(sw)});analysisBox.append(swatches)}});
if(img.complete&&img.naturalWidth)img.dispatchEvent(new Event('load'));
const grid=el('div',{class:'fields'}),ratingWrap=el('label',{},'Rating (1–5)'),rating=el('select');
[['','Not rated'],['1','1 — dislike'],['2','2'],['3','3 — neutral'],['4','4'],['5','5 — strongly like']].forEach(([v,t])=>rating.append(el('option',{value:v},t)));
rating.value=e.rating==null?'':String(e.rating);rating.addEventListener('change',()=>e.rating=rating.value?Number(rating.value):null);ratingWrap.append(rating);grid.append(ratingWrap);
const confWrap=el('label',{},'Confidence'),conf=el('select');[['','Not set'],['low','Low'],['medium','Medium'],['high','High']].forEach(([v,t])=>conf.append(el('option',{value:v},t)));
conf.value=e.confidence||'';conf.addEventListener('change',()=>e.confidence=conf.value);confWrap.append(conf);grid.append(confWrap);
fields.forEach(field=>{const wrap=el('label',{class:field==='avoid'?'full':''},labels[field]+' (comma-separated)'),input=el('input',{type:'text',value:Array.isArray(e[field])?e[field].join(', '):e[field]||''});input.addEventListener('input',()=>e[field]=input.value.split(',').map(x=>x.trim()).filter(Boolean));wrap.append(input);grid.append(wrap)});
const noteWrap=el('label',{class:'full'},'Human review notes'),notes=el('textarea');notes.value=e.notes||'';notes.addEventListener('input',()=>e.notes=notes.value);noteWrap.append(notes);grid.append(noteWrap);
const visionWrap=el('label',{class:'full'},'AI vision analysis (paste returned JSON or structured notes)'),vision=el('textarea',{class:'vision-notes',placeholder:'Paste structured visual analysis here; observations are not verified company facts.'});vision.value=e.vision_analysis_text||'';vision.addEventListener('input',()=>e.vision_analysis_text=vision.value);visionWrap.append(vision);grid.append(visionWrap);
const visionTools=el('div',{class:'vision-tools'}),copyPrompt=el('button',{type:'button',class:'vision-prompt'},'Copy AI vision prompt');copyPrompt.addEventListener('click',async()=>{const kind=item.kind==='references'?'DESIGN REFERENCE':'REAL BRAND / COMPANY IMAGE';const prompt='Analyze the single attached image as a multimodal visual reviewer. Image category: '+kind+'. File reference: '+item.path+'. Return valid JSON only with keys observations, composition, palette, lighting, typography, materials_and_surfaces, mood, possible_page_uses, uncertainties. Separate direct observation from interpretation. Do not identify people. Do not infer company names, product specifications, certifications, capacities, materials, origin, or claims not visibly established. For design references, describe reusable design traits, not reference-brand identity. For company images, describe the actual visible scene. Mention uncertainty explicitly. Do not invent illegible text.';try{await navigator.clipboard.writeText(prompt);status.textContent='Vision prompt copied. Attach this exact image in a multimodal chat and paste the prompt.'}catch(err){status.textContent='Clipboard unavailable; copy the prompt manually from this card.'}});visionTools.append(copyPrompt);body.append(visionTools);body.append(grid);card.append(body);root.append(card);
});status.textContent=(data.items||[]).length+' images · edit fields and export JSON.'}
document.getElementById('import').addEventListener('change',async ev=>{const f=ev.target.files[0];if(!f)return;try{const obj=JSON.parse(await f.text());Object.assign(entries,obj.entries||{});render();status.textContent='Existing review loaded.'}catch(e){status.textContent='Invalid review JSON: '+e.message}});
document.getElementById('export').addEventListener('click',()=>{const out={schema_version:1,instructions:'Human-authored visual review. Empty fields mean unknown.',entries};const blob=new Blob([JSON.stringify(out,null,2)+'\\n'],{type:'application/json'}),url=URL.createObjectURL(blob),a=el('a',{href:url,download:'visual-review.json'});document.body.append(a);a.click();a.remove();URL.revokeObjectURL(url);status.textContent='Exported visual-review.json. Replace the file in output, then run visual-profile.'});
render();
})();"""

def build_visual_catalog(tool_dir: Path, metadata_fn, brand_images_root: Path | None = None):
    tool_dir = Path(tool_dir).resolve()
    brand_images_root = Path(brand_images_root).resolve() if brand_images_root else tool_dir / "images"
    output_dir = tool_dir / "output"
    output_dir.mkdir(parents=True, exist_ok=True)
    groups = [
        ("references", tool_dir / "references", "Visual references"),
        ("brand_images", brand_images_root, "Actual brand and company images"),
    ]
    records = []
    sections = []
    for key, root, title in groups:
        items = [_item(path, root, output_dir, key, metadata_fn) for path in _files(root)]
        records.extend(items)
        cards = []
        for item in items:
            alt = html.escape(f'{title}: {item["path"]}', quote=True)
            label = html.escape(item["path"])
            tags = [item.get("format", "unknown"), item.get("orientation", "unknown"), item["dimensions_label"]]
            tag_html = "".join(f'<span class="tag">{html.escape(str(tag))}</span>' for tag in tags if tag)
            warning = f'<p class="facts">{html.escape(item["warning"])}</p>' if item.get("warning") else ""
            cards.append(
                '<article class="item"><div class="preview">'
                f'<img src="{html.escape(item["href"], quote=True)}" alt="{alt}" loading="lazy" decoding="async">'
                '</div><div class="meta">'
                f'<div class="name">{label}</div><div>{tag_html}</div>{warning}'
                '</div></article>'
            )
        content = "".join(cards) if cards else '<p class="empty">No image files found in this folder yet.</p>'
        sections.append(f'<section><h2>{html.escape(title)} <span class="muted">({len(items)})</span></h2><div class="grid">{content}</div></section>')
    page = (
        '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width,initial-scale=1">'
        '<title>Visual input catalog</title><link rel="stylesheet" href="visual-catalog.css">'
        '</head><body><main><h1>Visual input catalog</h1>'
        '<p class="intro">Offline review gallery. Geometry and filenames are metadata only; '
        'they do not describe image subjects, brand mood, or factual product attributes.</p>'
        + "".join(sections) + '</main></body></html>'
    )
    (output_dir / "visual-catalog.html").write_text(page + "\n", encoding="utf-8")
    (output_dir / "visual-catalog.css").write_text(CSS + "\n", encoding="utf-8")
    embedded = json.dumps({"items": records}, ensure_ascii=False).replace("<", "\\u003c").replace("&", "\\u0026")
    review_page = (
        '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width,initial-scale=1">'
        '<title>Visual reference review</title><link rel="stylesheet" href="visual-review.css"></head><body><main>'
        '<header><div><h1>Visual reference review</h1><p class="hint">Rate references and record what you actually prefer. Brand photos are not preference votes.</p></div>'
        '<div class="actions"><label class="file-label">Import review JSON <input id="import" type="file" accept=".json,application/json" class="hidden"></label>'
        '<button id="export" class="primary">Export review JSON</button></div></header>'
        '<p id="status" class="status" role="status"></p><div id="cards" class="grid"></div>'
        f'<script id="visual-data" type="application/json">{embedded}</script>'
        '<script src="visual-review.js" defer></script></main></body></html>'
    )
    (output_dir / "visual-review.html").write_text(review_page + "\n", encoding="utf-8")
    (output_dir / "visual-review.css").write_text(REVIEW_CSS + "\n", encoding="utf-8")
    (output_dir / "visual-review.js").write_text(REVIEW_JS + "\n", encoding="utf-8")
    index = {
        "purpose": "Visual review aid, not automated semantic or aesthetic image analysis.",
        "reference_count": sum(x["kind"] == "references" for x in records),
        "brand_image_count": sum(x["kind"] == "brand_images" for x in records),
        "items": records,
    }
    (output_dir / "visual-input-index.json").write_text(json.dumps(index, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return index
