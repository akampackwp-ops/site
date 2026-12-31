"""Build isolated browser previews for each generated layout concept."""
from __future__ import annotations
import html
import json
import re
import shutil
import tempfile
from pathlib import Path

def _page_skeleton(path, page_name, spec):
    lang=spec.get("lang","fa")
    direction=spec.get("dir","rtl" if lang in {"fa","ar","he","ur"} else "ltr")
    path.write_text(
        '<!doctype html>\n'
        f'<html lang="{html.escape(str(lang), quote=True)}" dir="{direction}">\n'
        '<head>\n<meta charset="utf-8">\n'
        '<meta name="viewport" content="width=device-width, initial-scale=1">\n'
        '<title></title>\n</head>\n<body>\n</body>\n</html>\n',
        encoding="utf-8")

def _extract_block(text, start, end):
    if text.count(start)!=1 or text.count(end)!=1:
        raise ValueError(f"Expected exactly one generated block: {start}")
    a=text.index(start)
    b=text.index(end,a)+len(end)
    return text[a:b].strip()+"\n"

def _preview_document(source_html, css_name, js_name=None):
    doc=source_html.replace("</head>",f'  <link rel="stylesheet" href="{css_name}">\n</head>',1)
    if js_name:
        doc=doc.replace("</body>",f'  <script src="{js_name}" defer></script>\n</body>',1)
    return doc

def build_layout_previews(concepts_report, output_dir, site_root="", overwrite=False, expected_page=None):
    report_path=Path(concepts_report).expanduser().resolve()
    try:
        report=json.loads(report_path.read_text(encoding="utf-8-sig"))
    except (OSError,json.JSONDecodeError) as exc:
        raise ValueError(f"Cannot read concepts report: {exc}") from exc
    concepts=report.get("concepts")
    if not isinstance(concepts,list) or len(concepts)!=3:
        raise ValueError("A concepts report containing exactly three concepts is required.")
    page=report.get("page")
    if not isinstance(page,str) or Path(page).name!=page or not page.lower().endswith(".html"):
        raise ValueError("Concept report contains an invalid page name.")
    if expected_page and page != expected_page:
        raise ValueError(f"Concept report page mismatch: expected {expected_page}, got {page}.")
    required_ids={"narrative","image-led","conversion"}
    validated=[]
    seen=set()
    for concept in concepts:
        if not isinstance(concept,dict):
            raise ValueError("Each concept entry must be an object.")
        key=concept.get("id")
        if key not in required_ids or key in seen:
            raise ValueError(f"Unsupported or duplicate layout concept id: {key!r}")
        seen.add(key)
        spec_value=concept.get("spec_path")
        if not isinstance(spec_value,str) or not spec_value.strip():
            raise ValueError(f"Concept {key} has no specification path.")
        spec_path=Path(spec_value).expanduser().resolve()
        if spec_path.is_symlink() or not spec_path.is_file():
            raise ValueError(f"Concept spec not found or not a regular file: {spec_path}")
        validated.append((concept,key,spec_path))
    if seen != required_ids:
        raise ValueError("Concept report must contain narrative, image-led, and conversion concepts exactly once.")
    base=Path(output_dir).expanduser().resolve()/f"{Path(page).stem}.layout-previews"
    if base.is_symlink():
        raise ValueError(f"Refusing to replace a symbolic-link preview directory: {base}")
    if base.exists() and any(base.iterdir()) and not overwrite:
        raise FileExistsError(f"Preview directory already contains files: {base}. Use --overwrite to replace it.")
    if base.exists() and overwrite:
        shutil.rmtree(base)
    base.mkdir(parents=True,exist_ok=True)
    from page_builder import build_page
    built=[]
    for concept,key,spec_path in validated:
        target=base/key
        target.mkdir(parents=True,exist_ok=True)
        with tempfile.TemporaryDirectory(prefix="html-layout-preview-") as tmp:
            workspace=Path(tmp)
            pages=workspace/"pages"
            pages.mkdir()
            raw=json.loads(spec_path.read_text(encoding="utf-8-sig"))
            _page_skeleton(pages/page,page,raw)
            css_start,css_end="/* "+page+" */","/* END "+page+" */"
            (workspace/"page-new.css").write_text(css_start+"\n"+css_end+"\n",encoding="utf-8")
            (workspace/"page-new.js").write_text("// "+page+"\n// END "+page+"\n",encoding="utf-8")
            result=build_page(workspace,page,spec_path,site_root,preview=True)
            generated_html=Path(result["html"]).read_text(encoding="utf-8")
            css=_extract_block(Path(result["css"]).read_text(encoding="utf-8"),css_start,css_end)
            js_path=workspace/"page-new.js"
            js_block=_extract_block(js_path.read_text(encoding="utf-8"),"// "+page,"// END "+page)
            css_file=target/"preview.css"
            css_file.write_text(css,encoding="utf-8")
            js_file=None
            js_lines=js_block.splitlines()
            has_js=len(js_lines)>2 and any(line.strip() for line in js_lines[1:-1])
            if has_js:
                js_file=target/"preview.js"
                js_file.write_text(js_block,encoding="utf-8")
            preview_html=_preview_document(generated_html,"preview.css","preview.js" if js_file else None)
            (target/"index.html").write_text(preview_html,encoding="utf-8")
        built.append({"id":key,"title":concept.get("title",key),"directory":str(target),
                      "html":str(target/"index.html"),"css":str(css_file),
                      "js":str(js_file) if js_file else None,"spec":str(spec_path)})
    cards=[]
    for item in built:
        title=html.escape(str(item["title"]))
        rel=f'{item["id"]}/index.html'
        cards.append(f'<section><h2>{title}</h2><iframe title="{title}" src="{rel}" loading="lazy"></iframe><p><a href="{rel}" target="_blank" rel="noopener">Open full preview</a></p></section>')
    gallery='''<!doctype html>
<html lang="en" dir="ltr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Layout concept comparison</title>
<style>
*{box-sizing:border-box}body{margin:0;padding:24px;font:16px/1.5 system-ui,sans-serif;background:#f4f6f8;color:#17202a}
main{max-width:1600px;margin:auto}h1{margin:0 0 8px}.intro{color:#52606d;margin:0 0 24px}
.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px}
section{min-width:0;background:#fff;border:1px solid #d8dee5;border-radius:10px;padding:14px}
h2{font-size:18px;margin:0 0 12px}iframe{display:block;width:100%;height:720px;border:1px solid #d8dee5;background:#fff}
a{color:#155eef}@media(max-width:900px){.grid{grid-template-columns:1fr}iframe{height:650px}}
</style></head><body><main><h1>Layout concept comparison</h1>
<p class="intro">Independent previews generated from one source specification. Compare each concept at full size before selecting one.</p>
<div class="grid">'''+''.join(cards)+'''</div></main></body></html>'''
    gallery_path=base/"index.html"
    gallery_path.write_text(gallery,encoding="utf-8")
    manifest={"schema_version":1,"page":page,"generated_at":__import__("datetime").datetime.now(__import__("datetime").timezone.utc).isoformat(),
              "preview_root":str(base),"gallery":str(gallery_path),"previews":built,
              "source_spec_modified":False,"production_files_modified":False}
    manifest_path=base/"preview-manifest.json"
    manifest_path.write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    return {"page":page,"preview_root":str(base),"gallery":str(gallery_path),"manifest_path":str(manifest_path),"previews":built,
            "source_spec_modified":False,"production_files_modified":False,
            "note":"Previews are isolated output artifacts. They do not update production HTML, shared CSS/JS, or CMS files."}
