"""Static structural HTML, local-reference and conservative CSS audit."""
import json,re
from datetime import datetime,timezone
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlsplit

class Scan(HTMLParser):
 def __init__(self):
  super().__init__(); self.ids=[]; self.images=[]; self.refs=[]; self.inline=[]; self.events=[]; self.tags=[]
 def handle_starttag(self,tag,attrs):
  d=dict(attrs); self.tags.append(tag)
  if d.get("id"): self.ids.append(d["id"])
  if tag=="img": self.images.append(d)
  for k in ("src","href"):
   if d.get(k): self.refs.append((tag,d[k]))
  if d.get("style"): self.inline.append(tag)
  self.events.extend(tag+"["+k+"]" for k in d if k.lower().startswith("on"))

def _rules(path):
 text=re.sub(r"/\*.*?\*/","",path.read_text(encoding="utf-8-sig",errors="replace"),flags=re.S)
 rules=[]
 for m in re.finditer(r"([^{}]+)\{([^{}]*)\}",text):
  sel=m.group(1).strip()
  if not sel or sel.startswith("@"): continue
  props={}
  for d in m.group(2).split(";"):
   if ":" in d:
    k,v=d.split(":",1); props[k.strip().lower()]=v.strip()
  rules.append((sel,props))
 return rules

def audit_page(html_path,css_paths=(),output_dir=None,page_name=None):
 src=Path(html_path).resolve()
 if not src.is_file(): raise SystemExit("HTML file not found: "+str(src))
 raw=src.read_text(encoding="utf-8-sig",errors="replace"); scan=Scan()
 try: scan.feed(raw); scan.close()
 except Exception: pass
 findings=[]
 def add(sev,code,msg,**kw): findings.append(dict(severity=sev,code=code,message=msg,**kw))
 for ident in sorted({x for x in scan.ids if scan.ids.count(x)>1}): add("error","duplicate-id","Duplicate id attribute: "+ident,id=ident)
 if not re.search(r"<!doctype\s+html",raw,re.I): add("warning","missing-doctype","HTML5 doctype is missing.")
 if not re.search(r"<html\b[^>]*\blang\s*=",raw,re.I): add("warning","missing-language","Root html has no lang attribute.")
 if not re.search(r"<meta\b[^>]*charset\s*=",raw,re.I): add("error","missing-charset","Character encoding declaration is missing.")
 if not re.search(r"<meta\b[^>]*name\s*=\s*['\"]viewport",raw,re.I): add("warning","missing-viewport","Responsive viewport meta is missing.")
 h1=len(re.findall(r"<h1\b",raw,re.I))
 if not h1: add("warning","missing-h1","No H1 heading was found.")
 if h1>1: add("warning","multiple-h1","More than one H1 was found; review hierarchy.")
 for im in scan.images:
  if not im.get("alt","").strip(): add("warning","image-alt-missing","Image has no meaningful alt attribute.",src=im.get("src",""))
 for tag in scan.inline: add("warning","inline-style","Inline style attribute detected.",element=tag)
 for event in scan.events: add("warning","inline-event-handler","Inline event handler detected.",element=event)
 for tag,url in scan.refs:
  p=urlsplit(url)
  if not p.scheme and not p.netloc and p.path and not url.startswith("//"):
   if not (src.parent/p.path).resolve().exists(): add("error","missing-local-reference","Local linked resource does not exist.",tag=tag,url=url)
 seen={}; rule_count=0
 for css in css_paths:
  cp=Path(css).resolve()
  if not cp.is_file(): add("warning","css-file-missing","CSS file not found.",file=str(cp)); continue
  try: rules=_rules(cp)
  except OSError: continue
  rule_count+=len(rules)
  for selector,props in rules:
   for prop,value in props.items():
    key=(selector,prop)
    if key in seen and seen[key][1]!=value:
     add("warning","selector-property-conflict","Same selector/property has different values in scanned CSS files.",selector=selector,property=prop,first_file=str(seen[key][0]),first_value=seen[key][1],second_file=str(cp),second_value=value)
    seen[key]=(cp,value)
 counts={x:sum(f["severity"]==x for f in findings) for x in ("error","warning","info")}
 status="errors_found" if counts["error"] else "review_required" if counts["warning"] else "no_static_findings"
 result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"page":page_name or src.name,"html_file":str(src),"css_files":[str(Path(x).resolve()) for x in css_paths],"summary":{"status":status,"elements":len(scan.tags),"images":len(scan.images),"local_references_checked":len(scan.refs),"css_rules":rule_count,"findings":counts},"findings":findings,"approval":{"static_audit_passed":False,"visual_approval":False,"production_ready":False},"limitations":["HTMLParser is not a full HTML5 validator.","CSS parser does not model specificity, cascade, variables, imports, layers or nested media rules.","Local URL checks do not model server routing, CMS rewriting or base URLs.","A clean report is not browser, accessibility, SEO, security or performance certification."]}
 if output_dir:
  out=Path(output_dir); out.mkdir(parents=True,exist_ok=True); stem=Path(result["page"]).stem
  jp=out/(stem+".validation-audit.json"); mp=out/(stem+".validation-audit.md")
  jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
  lines=["# Static validation audit — "+result["page"],"","- Status: "+status,"- Findings: "+str(len(findings)),"","## Findings"]
  lines += ["- ["+x["severity"].upper()+"] "+x["code"]+" — "+x["message"] for x in findings] or ["- No static findings."]
  lines += ["","## Limitations"]+["- "+x for x in result["limitations"]]
  mp.write_text("\n".join(lines)+"\n",encoding="utf-8"); result["json_path"]=str(jp); result["markdown_path"]=str(mp)
 return result
