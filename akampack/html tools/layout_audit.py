"""Read-only HTML/CSS layout audit with explicitly heuristic text-capacity estimates."""
from __future__ import annotations
import json, re
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlsplit, unquote
from datetime import datetime, timezone

SECTION_TAGS={"section","article"}
def _length(value):
    if not value: return None
    m=re.fullmatch(r"\s*(-?\d+(?:\.\d+)?)\s*(px|rem|em|%)?\s*",str(value))
    if not m: return None
    return {"value":float(m.group(1)),"unit":m.group(2) or "px"}

def _px(value, root_font=16, parent_font=16):
    parsed=_length(value)
    if not parsed:return None
    n,u=parsed["value"],parsed["unit"]
    if u=="px":return n
    if u=="rem":return n*root_font
    if u=="em":return n*parent_font
    return None

def _decls(body):
    result={}
    for part in body.split(";"):
        if ":" not in part:continue
        k,v=part.split(":",1); result[k.strip().lower()]=v.strip()
    return result

def parse_css(source, origin):
    source=re.sub(r"/\*.*?\*/","",source,flags=re.S)
    rules=[]
    pattern=re.compile(r"([^{}]+)\{([^{}]*)\}")
    for m in pattern.finditer(source):
        selector=m.group(1).strip()
        if not selector or selector.startswith("@"):continue
        stack=[]; active_media=[]
        for token in re.finditer(r"@media\s*([^{]+)\{|@supports\s*([^{]+)\{|@container\s*([^{]+)\{|[{}]",source[:m.start()]):
            value=token.group(0)
            if value.endswith("{"):
                kind="media" if value.startswith("@media") else ("supports" if value.startswith("@supports") else "container")
                label=next((x for x in token.groups() if x),kind).strip()
                stack.append((kind,label))
            elif value=="}" and stack:stack.pop()
        active_media=[label for kind,label in stack if kind=="media"]
        rules.append({"selector":selector,"declarations":_decls(m.group(2)),"origin":origin,
                      "media_context":" and ".join(active_media) if active_media else "base",
                      "at_rule_context":[{"type":kind,"condition":label} for kind,label in stack]})
    return rules

class PageScan(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True); self.nodes=[]; self.stack=[]; self.stylesheets=[]
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=="link" and "stylesheet" in a.get("rel","").lower().split() and a.get("href"):
            self.stylesheets.append(a["href"])
        parent=self.stack[-1] if self.stack else None
        node={"tag":tag,"id":a.get("id",""),"classes":a.get("class","").split(),"attrs":a,
              "parent":parent,"text":"","children":[]}
        idx=len(self.nodes); self.nodes.append(node)
        if parent is not None:self.nodes[parent]["children"].append(idx)
        if tag not in {"area","base","br","col","embed","hr","img","input","link","meta","param","source","track","wbr"}:
            self.stack.append(idx)
    def handle_endtag(self,tag):
        for i in range(len(self.stack)-1,-1,-1):
            if self.nodes[self.stack[i]]["tag"]==tag:
                del self.stack[i:]; break
    def handle_data(self,data):
        for idx in self.stack:self.nodes[idx]["text"]+=data

def _selector_matches(selector,node):
    # Conservative support for simple compound selectors; unsupported combinators are skipped.
    selector=selector.strip()
    if not selector or any(x in selector for x in (">","+","~",":","[","]"," ")):
        return False
    tag=re.match(r"^[a-zA-Z][\w-]*",selector)
    if tag and node["tag"]!=tag.group(0).lower():return False
    ids=re.findall(r"#([\w-]+)",selector)
    classes=re.findall(r"\.([\w-]+)",selector)
    if ids and node["id"] not in ids:return False
    return all(x in node["classes"] for x in classes) and bool(tag or ids or classes)

def _effective_rules(node,rules):
    matched=[]
    for rule in rules:
        if rule["media_context"]!="base":continue
        for selector in rule["selector"].split(","):
            if _selector_matches(selector,node):
                matched.append(rule);break
    # Approximate order only. Specificity and !important are not fully implemented.
    props={}
    for rule in matched:props.update(rule["declarations"])
    return props,matched

def audit_layout(html_path, css_paths=(), output_dir=None, page_name=None):
    html_path=Path(html_path)
    if not html_path.is_file():raise SystemExit(f"HTML file not found: {html_path}")
    scan=PageScan();scan.feed(html_path.read_text(encoding="utf-8-sig",errors="replace"))
    rules=[]
    for css in css_paths:
        p=Path(css)
        if p.is_file():rules.extend(parse_css(p.read_text(encoding="utf-8-sig",errors="replace"),str(p)))
    sections=[]
    for idx,node in enumerate(scan.nodes):
        if node["tag"] not in SECTION_TAGS and not (node["tag"]=="div" and ({"section","hero","content","container"}&set(node["classes"]))):
            continue
        text=re.sub(r"\s+"," ",node["text"]).strip()
        props,matched=_effective_rules(node,rules)
        width=props.get("max-width") or props.get("width")
        font=_px(props.get("font-size") or "16px") or 16
        line=_px(props.get("line-height"),parent_font=font)
        if line is None and props.get("line-height") and re.fullmatch(r"\d+(?:\.\d+)?",props["line-height"]):
            line=float(props["line-height"])*font
        pad_l=_px(props.get("padding-left") or props.get("padding") or "0")
        pad_r=_px(props.get("padding-right") or props.get("padding") or "0")
        width_px=_px(width)
        inner=width_px-(pad_l or 0)-(pad_r or 0) if width_px else None
        chars_per_line=round(inner/(font*0.52)) if inner and font else None
        sections.append({
          "node_index":idx,"tag":node["tag"],"id":node["id"],"classes":node["classes"],
          "text_characters":len(text),"text_excerpt":text[:180],
          "matched_base_css_rules":[{"selector":r["selector"],"origin":r["origin"]} for r in matched],
          "layout_signals":{"width":width,"max_width":props.get("max-width"),"font_size":props.get("font-size"),
             "line_height":props.get("line-height"),"height":props.get("height"),"min_height":props.get("min-height"),
             "padding":props.get("padding"),"display":props.get("display"),"grid_template_columns":props.get("grid-template-columns"),
             "flex_direction":props.get("flex-direction")},
          "heuristic_text_measure":{"inner_width_px":round(inner,2) if inner else None,"font_size_px":font,
             "estimated_characters_per_line":chars_per_line,
             "status":"rough_width_estimate_only" if chars_per_line else "insufficient_static_width_information"}
        })
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"status":"static_layout_audit_requires_browser_review",
      "source_html":str(html_path),"source_stylesheets":list(map(str,css_paths)),"linked_stylesheets_in_html":scan.stylesheets,
      "sections":sections,
      "limitations":["CSS parser supports only simple flat rules; nested at-rules, variables, calc(), container queries and full selector semantics are not resolved.",
       "Cascade, specificity, inheritance, pseudo-elements, JavaScript mutations and runtime CMS output are not computed exactly.",
       "Responsive media rules are inventoried only as source context and are not simulated at viewport sizes.",
       "Character-per-line is a rough Latin/Persian-neutral estimate based on width and font size; glyph metrics, font loading, direction and actual wrapping differ.",
       "No screenshot, browser layout engine, viewport or computed style is available in this static audit. Never treat estimates as final text limits."],
      "approval":{"layout_reviewed_in_browser":False,"responsive_states_reviewed":False,"text_fit_confirmed":False,"html_generation_authorized":False}}
    if output_dir:
        out=Path(output_dir);out.mkdir(parents=True,exist_ok=True);stem=Path(page_name or html_path.name).stem
        jp=out/(stem+".layout-audit.json");mp=out/(stem+".layout-audit.md")
        jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
        lines=[f"# Static layout audit: {page_name or html_path.name}","","- Status: static inspection; browser verification required",f"- Sections detected: {len(sections)}",""]
        for s in sections:
            lines += [f"## {s['tag']} #{s['id']} .{' .'.join(s['classes'])}",f"- Text: {s['text_characters']} characters",f"- CSS width: {s['layout_signals']['width'] or '[not resolved]'}",f"- Font size: {s['layout_signals']['font_size'] or '[inherited/unknown]'}",f"- Estimated characters per line: {s['heuristic_text_measure']['estimated_characters_per_line'] or '[unknown]'}",f"- Matched rules: {len(s['matched_base_css_rules'])}"]
        lines += ["","## Limitations"]+["- "+x for x in result["limitations"]]+["","No browser or HTML-generation approval is granted."]
        mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
        result["json_path"]=str(jp);result["markdown_path"]=str(mp)
    return result
