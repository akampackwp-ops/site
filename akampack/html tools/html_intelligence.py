"""Read-only intelligence analysis for reusable HTML production."""
from __future__ import annotations
import json, re, os
from collections import Counter
from html.parser import HTMLParser
from pathlib import Path

SKIP={".git","node_modules","__pycache__",".venv","venv","dist","build"}
DOC_NAMES={
 "cms": [
  "README.md","website-development/DEVELOPMENT_STANDARDS.md",
  "website-development/PERFORMANCE_STANDARDS.md","user-preferences/CREATIVE_PROFILE.md",
  "website-development/php-managed-website/README.md",
  "website-development/php-managed-website/CONTENT_OPERATIONS_LIFECYCLE.md",
  "website-development/php-managed-website/DECISIONS.md"],
 "seo": [
  "website-development/php-managed-website/order-chatgpt/seo/README.md",
  "website-development/php-managed-website/order-chatgpt/seo/README.md"]
}
class MarkupScan(HTMLParser):
 def __init__(self):
  super().__init__(convert_charrefs=True); self.classes=Counter(); self.ids=Counter(); self.tags=Counter(); self.assets=[]; self.meta=[]; self.headings=[]; self._heading=None
 def handle_starttag(self, tag, attrs):
  a=dict(attrs); self.tags[tag]+=1
  for c in a.get("class","").split(): self.classes[c]+=1
  if a.get("id"): self.ids[a["id"]]+=1
  if tag in ("script","link","img","source"):
   key="src" if tag in ("script","img","source") else "href"
   if a.get(key): self.assets.append({"tag":tag,"attribute":key,"value":a[key]})
  if tag=="meta": self.meta.append(a)
  if tag in ("h1","h2","h3","h4","h5","h6"): self._heading=[tag,""]
 def handle_data(self,data):
  if self._heading is not None: self._heading[1]+=data
 def handle_endtag(self,tag):
  if self._heading and tag==self._heading[0]:
   self.headings.append({"tag":self._heading[0],"text":self._heading[1].strip()}); self._heading=None

def walk_files(root, suffixes=None):
 if not root.is_dir(): return
 for base,dirs,files in os.walk(root,followlinks=False):
  dirs[:]=sorted(d for d in dirs if d not in SKIP and not (Path(base)/d).is_symlink())
  for n in sorted(files):
   p=Path(base)/n
   if p.is_symlink() or not p.is_file(): continue
   if suffixes is None or p.suffix.lower() in suffixes: yield p

def analyze(site_root:Path, base_root:Path, tool_dir:Path):
 docs_cms=base_root.parent/"docs-cms"
 published=base_root/"published"/"fa"
 assets=base_root/"assets"
 cms_docs=[]; seo_docs=[]
 for group, rels in DOC_NAMES.items():
  for rel in rels:
   p=docs_cms/rel
   if p.is_file():
    item={"path":str(p),"relative_path":rel,"bytes":p.stat().st_size}
    try: item["text"]=p.read_text(encoding="utf-8-sig",errors="replace")
    except OSError as e: item["warning"]=str(e)
    (seo_docs if group=="seo" else cms_docs).append(item)
 for rel in ["SEO_70_STAGE_IMPLEMENTATION.md","SEO_NEXT_30_STAGES.md"]:
  p=base_root/"order-chatgpt"/"seo"/rel
  if p.is_file():
   seo_docs.append({"path":str(p),"relative_path":"akampack/order-chatgpt/seo/"+rel,"bytes":p.stat().st_size,"text":p.read_text(encoding="utf-8-sig",errors="replace")})
 css_rules={}; css_tokens={}; js_files=[]; asset_inventory=[]
 for p in walk_files(assets,{".css",".js",".woff",".woff2",".ttf",".otf",".svg"}):
  rel=p.relative_to(assets).as_posix(); asset_inventory.append({"path":rel,"bytes":p.stat().st_size})
  if p.suffix.lower()==".css":
   try: raw=p.read_text(encoding="utf-8",errors="replace")
   except OSError: continue
   classes=set(re.findall(r"\.([_a-zA-Z][\w-]*)",raw))
   ids=set(re.findall(r"#([_a-zA-Z][\w-]*)",raw))
   vars_=set(re.findall(r"--([\w-]+)\\s*:",raw))
   css_rules[rel]={"classes":sorted(classes),"ids":sorted(ids),"variables":sorted(vars_)}
  elif p.suffix.lower()==".js": js_files.append(rel)
 html_stats={}; html_classes=Counter(); html_ids=Counter(); tags=Counter(); samples=[]
 if published.is_dir():
  for p in walk_files(published,{".html"}):
   try: raw=p.read_text(encoding="utf-8",errors="replace")
   except OSError: continue
   parser=MarkupScan()
   try: parser.feed(raw)
   except Exception: pass
   rel=p.relative_to(published).as_posix()
   html_stats[rel]={"bytes":len(raw.encode("utf-8")),"classes":dict(parser.classes),"ids":dict(parser.ids),"tags":dict(parser.tags),"headings":parser.headings,"assets":parser.assets,"meta":parser.meta}
   html_classes.update(parser.classes); html_ids.update(parser.ids); tags.update(parser.tags)
   if len(samples)<5: samples.append(rel)
 css_classes=Counter()
 for data in css_rules.values(): css_classes.update(data["classes"])
 common=[{"class":c,"html_usage":n,"css_defined":c in css_classes} for c,n in html_classes.most_common()]
 unstyled=[x for x in common if not x["css_defined"]]
 defined_not_seen=sorted(c for c in css_classes if c not in html_classes)
 out=tool_dir/"output"; out.mkdir(parents=True,exist_ok=True)
 def dump(name,obj): (out/name).write_text(json.dumps(obj,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
 cms_index=[{k:v for k,v in x.items() if k!="text"} for x in cms_docs]
 seo_index=[{k:v for k,v in x.items() if k!="text"} for x in seo_docs]
 dump("cms-rules-index.json",cms_docs); dump("seo-rules-index.json",seo_docs)
 dump("html-patterns.json",{"published_root":str(published),"pages":html_stats,"class_usage":common,"ids":html_ids.most_common(),"tags":tags.most_common(),"sample_pages":samples})
 dump("code-intelligence.json",{"assets_root":str(assets),"css":css_rules,"js_files":js_files,"asset_inventory":asset_inventory,"classes_defined_count":len(css_classes),"classes_seen_in_html_count":len(html_classes),"html_classes_without_css_match":unstyled,"css_classes_not_seen_in_sample_html":defined_not_seen})
 report=[
 "# CMS and code intelligence",
 f"- CMS documentation root: {docs_cms} ({len(cms_docs)} selected documents)",
 f"- SEO documentation: {len(seo_docs)} selected documents",
 f"- Published Persian HTML root: {published} ({len(html_stats)} pages)",
 f"- Shared asset root: {assets} ({len(asset_inventory)} CSS/JS/font/icon files)",
 f"- CSS class selectors discovered: {len(css_classes)}",
 f"- Classes found in published HTML: {len(html_classes)}",
 f"- HTML classes without a matching CSS class selector: {len(unstyled)} (review; dynamic/combined selectors may be false positives)",
 "",
 "## Rules",
 "- Treat docs-cms as the technical source of truth; brand facts must come only from the target project's docs-brand.",
 "- Read SEO documents as public-page quality guidance; do not copy SEO queue/workflow machinery into generated HTML.",
 "- Reuse a class only after confirming its CSS definition and relevant behavior.",
 "- Never assume a CSS class is reusable from its HTML name alone.",
 "- Published HTML is a structural reference, not proof that every existing design or claim is ideal.",
 "- Keep base assets read-only; add only necessary code to *-new output files.",
 "",
 "## Selected CMS documents"
 ]+[f"- {x['relative_path']}" for x in cms_docs]+["","## Selected SEO documents"]+[f"- {x['relative_path']}" for x in seo_docs]+["","## Sample published pages"]+[f"- {x}" for x in samples]
 (out/"CMS_CODE_INTELLIGENCE.md").write_text("\n".join(report)+"\n",encoding="utf-8")
 return {"cms_documents":len(cms_docs),"seo_documents":len(seo_docs),"published_html_pages":len(html_stats),"asset_files":len(asset_inventory),"css_classes":len(css_classes),"html_classes":len(html_classes),"html_classes_without_css_match":len(unstyled)}
