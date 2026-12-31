"""Declarative, allow-listed browser scenarios across desktop/tablet/mobile viewports."""
from __future__ import annotations
import json
from pathlib import Path
from urllib.parse import urlparse
from datetime import datetime, timezone

ALLOWED={"click","fill","check","uncheck","select_option","expect_visible","expect_hidden","expect_text","expect_attribute","expect_value","expect_document","wait_for","probe_aria_toggle","expect_form_validity"}
DEFAULT_VIEWPORTS=[
    {"name":"desktop","width":1440,"height":1000},
    {"name":"tablet","width":768,"height":1024},
    {"name":"mobile","width":390,"height":844},
]

def validate_scenario(data):
    if not isinstance(data,dict): raise ValueError("Scenario root must be an object.")
    steps=data.get("steps")
    if not isinstance(steps,list) or not steps: raise ValueError("Scenario must contain a non-empty steps array.")
    validated=[]
    for index,step in enumerate(steps,1):
        if not isinstance(step,dict): raise ValueError(f"Step {index} must be an object.")
        action=step.get("action")
        if action not in ALLOWED: raise ValueError(f"Step {index}: unsupported action {action!r}.")
        selector=step.get("selector")
        if action!="expect_document" and (not isinstance(selector,str) or not selector.strip() or len(selector)>500):
            raise ValueError(f"Step {index}: a non-empty CSS selector is required.")
        if action in {"fill","select_option"} and not isinstance(step.get("value"),str):
            raise ValueError(f"Step {index}: action {action} requires a string value.")
        if action in {"expect_text","expect_attribute","expect_value"} and not isinstance(step.get("expected"),str):
            raise ValueError(f"Step {index}: action {action} requires expected string.")
        if action=="expect_attribute" and not isinstance(step.get("attribute"),str):
            raise ValueError(f"Step {index}: expect_attribute requires attribute.")
        if action=="expect_form_validity" and not isinstance(step.get("expected_valid"),bool):
            raise ValueError(f"Step {index}: expect_form_validity requires boolean expected_valid.")
        if action=="probe_aria_toggle" and step.get("restore",True) is not True:
            raise ValueError(f"Step {index}: probe_aria_toggle must restore the original state.")
        if action=="expect_document":
            if step.get("property") not in {"dir","lang"} or not isinstance(step.get("expected"),str):
                raise ValueError(f"Step {index}: expect_document requires property dir/lang and expected string.")
        if action=="wait_for" and step.get("state","visible") not in {"attached","detached","visible","hidden"}:
            raise ValueError(f"Step {index}: unsupported wait_for state.")
        if step.get("allow_navigation"):
            raise ValueError(f"Step {index}: navigation overrides are prohibited.")
        validated.append(dict(step))
    if data.get("allow_form_submit") or data.get("allow_external_navigation"):
        raise ValueError("Form submission and external navigation are prohibited.")
    raw_viewports=data.get("viewports",DEFAULT_VIEWPORTS)
    if not isinstance(raw_viewports,list) or not raw_viewports or len(raw_viewports)>8:
        raise ValueError("viewports must contain 1 to 8 viewport objects.")
    viewports=[]
    names=set()
    for item in raw_viewports:
        if not isinstance(item,dict): raise ValueError("Each viewport must be an object.")
        name=item.get("name")
        width=item.get("width"); height=item.get("height")
        if not isinstance(name,str) or not name.strip() or name in names:
            raise ValueError("Viewport names must be non-empty and unique.")
        if not isinstance(width,int) or not isinstance(height,int) or not (240<=width<=3840 and 320<=height<=3000):
            raise ValueError(f"Invalid dimensions for viewport {name!r}.")
        names.add(name); viewports.append({"name":name,"width":width,"height":height})
    return validated,viewports

def run_scenarios(target, scenario_path, output_dir, page_name=None, timeout_ms=8000):
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        raise SystemExit("Playwright is required. Install with: python -m pip install playwright && python -m playwright install chromium.") from exc
    scenario_file=Path(scenario_path).expanduser().resolve()
    if not scenario_file.is_file(): raise SystemExit(f"Scenario file not found: {scenario_file}")
    try: data=json.loads(scenario_file.read_text(encoding="utf-8-sig"))
    except (OSError,json.JSONDecodeError) as exc: raise SystemExit(f"Cannot read scenario JSON: {exc}") from exc
    try: steps,viewports=validate_scenario(data)
    except ValueError as exc: raise SystemExit(str(exc)) from exc
    start=str(target); parsed=urlparse(start)
    if parsed.scheme not in {"http","https","file"}:
        local=Path(start).expanduser().resolve()
        if not local.is_file(): raise SystemExit(f"Target does not exist: {start}")
        start=local.as_uri()
    origin=urlparse(start)
    out=Path(output_dir); out.mkdir(parents=True,exist_ok=True)
    viewport_results=[]; blocked=[]
    with sync_playwright() as playwright:
        browser=playwright.chromium.launch(headless=True)
        try:
            for viewport in viewports:
                page_errors=[]; console_errors=[]; step_results=[]
                context=browser.new_context(viewport={"width":viewport["width"],"height":viewport["height"]})
                page=context.new_page(); page.set_default_timeout(timeout_ms)
                page.on("pageerror",lambda e, bucket=page_errors:bucket.append(str(e)[:600]))
                page.on("console",lambda m, bucket=console_errors:bucket.append(m.text[:400]) if m.type=="error" else None)
                def guard(route):
                    req=urlparse(route.request.url)
                    if req.scheme not in {"http","https","file","data","blob"}:
                        blocked.append({"viewport":viewport["name"],"url":route.request.url,"reason":"unsupported-scheme"}); route.abort(); return
                    if req.scheme in {"http","https"} and (req.scheme,req.netloc)!=(origin.scheme,origin.netloc) and route.request.is_navigation_request():
                        blocked.append({"viewport":viewport["name"],"url":route.request.url,"reason":"cross-origin-navigation"}); route.abort(); return
                    route.continue_()
                context.route("**/*",guard)
                nav_error=None
                try:
                    page.goto(start,wait_until="domcontentloaded",timeout=timeout_ms)
                    for i,step in enumerate(steps,1):
                        action=step["action"]; selector=step.get("selector"); locator=page.locator(selector).first if selector else None
                        item={"step":i,"action":action,"selector":selector,"status":"passed"}
                        try:
                            if action=="click":
                                if locator.evaluate("(e)=>e.type==='submit'||e.type==='reset'||e.tagName==='BUTTON'&&(!e.type||e.type==='submit'||e.type==='reset')"):
                                    raise ValueError("Clicking submit/reset controls is prohibited.")
                                before=page.url
                                locator.click()
                                if page.url!=before and (urlparse(page.url).scheme,urlparse(page.url).netloc)!=(origin.scheme,origin.netloc):
                                    raise ValueError("Scenario navigated away from the original origin.")
                            elif action=="fill":
                                if locator.evaluate("(e)=>!['INPUT','TEXTAREA'].includes(e.tagName)||['submit','button','file','image','reset','hidden'].includes(e.type)"):
                                    raise ValueError("fill is limited to visible text-like input and textarea elements.")
                                locator.fill(step["value"])
                            elif action in {"check","uncheck"}:
                                locator.check() if action=="check" else locator.uncheck()
                            elif action=="select_option": locator.select_option(label=step["value"])
                            elif action=="expect_visible": locator.wait_for(state="visible")
                            elif action=="expect_hidden": locator.wait_for(state="hidden")
                            elif action=="expect_text":
                                actual=locator.inner_text(); item["actual"]=actual[:500]
                                if step["expected"] not in actual: raise AssertionError(f"Expected text not found: {step['expected']}")
                            elif action=="expect_value":
                                actual=locator.input_value(); item["actual"]=actual
                                if actual!=step["expected"]: raise AssertionError(f"Expected value {step['expected']!r}; got {actual!r}")
                            elif action=="expect_attribute":
                                actual=locator.get_attribute(step["attribute"]); item["actual"]=actual
                                if actual!=step["expected"]: raise AssertionError(f"Expected {step['attribute']}={step['expected']!r}; got {actual!r}")
                            elif action=="expect_document":
                                actual=page.locator("html").get_attribute(step["property"]) or ""
                                item["actual"]=actual
                                if actual!=step["expected"]: raise AssertionError(f"Expected document {step['property']}={step['expected']!r}; got {actual!r}")
                            elif action=="expect_form_validity":
                                if locator.evaluate("(e)=>e.tagName!=='FORM'"):
                                    raise ValueError("expect_form_validity is limited to form elements.")
                                validity=locator.evaluate("f=>({valid:f.checkValidity(),fields:Array.from(f.elements).filter(e=>e.willValidate&&!e.checkValidity()).map(e=>({name:e.name||e.id||e.tagName.toLowerCase(),type:e.type||e.tagName.toLowerCase(),valueMissing:e.validity.valueMissing,typeMismatch:e.validity.typeMismatch,patternMismatch:e.validity.patternMismatch}))})")
                                item["actual"]=validity
                                if validity["valid"] is not step["expected_valid"]:
                                    raise AssertionError("Form validity did not match expected_valid.")
                            elif action=="probe_aria_toggle":
                                metadata=locator.evaluate("e=>({tag:e.tagName.toLowerCase(),type:e.type||'',expanded:e.getAttribute('aria-expanded'),controls:e.getAttribute('aria-controls')})")
                                if metadata["tag"]!="button" or metadata["type"]!="button" or metadata["expanded"] not in {"true","false"} or not metadata["controls"]:
                                    raise ValueError("probe_aria_toggle requires button[type=button][aria-expanded][aria-controls].")
                                target_id=metadata["controls"]
                                matches=page.locator("[id]").evaluate_all("(nodes,id)=>nodes.map((e,i)=>e.id===id?i:-1).filter(i=>i>=0)",target_id)
                                if len(matches)!=1:
                                    raise ValueError("aria-controls must reference exactly one existing element.")
                                controlled=page.locator("[id]").nth(matches[0])
                                before=metadata["expanded"]
                                before_visible=controlled.is_visible()
                                locator.click()
                                after=locator.get_attribute("aria-expanded")
                                after_visible=controlled.is_visible()
                                changed=after in {"true","false"} and after!=before and after_visible!=before_visible
                                locator.click()
                                restored=locator.get_attribute("aria-expanded")==before and controlled.is_visible()==before_visible
                                item["actual"]={"before":before,"after":after,"before_visible":before_visible,"after_visible":after_visible,"restored":restored}
                                if not changed or not restored:
                                    raise AssertionError("ARIA toggle did not change its controlled panel and restore its original state.")
                            elif action=="wait_for": locator.wait_for(state=step.get("state","visible"))
                        except Exception as exc:
                            item["status"]="failed"; item["error"]=str(exc)[:1000]
                        step_results.append(item)
                        if item["status"]=="failed": break
                except Exception as exc: nav_error=str(exc)[:1000]
                screenshot=out/f"{Path(page_name or 'page').stem}.{viewport['name']}.scenario.png"
                try: page.screenshot(path=str(screenshot),full_page=True)
                except Exception: screenshot=None
                viewport_results.append({"viewport":viewport,"status":"failed" if nav_error or page_errors or any(x["status"]=="failed" for x in step_results) or len(step_results)!=len(steps) else "passed",
                    "steps":step_results,"javascript_errors":page_errors,"console_errors":console_errors,"navigation_error":nav_error,
                    "screenshot":str(screenshot) if screenshot else None,"document":{"url":page.url if not nav_error else start}})
                context.close()
        finally: browser.close()
    total_passed=sum(x["status"]=="passed" for v in viewport_results for x in v["steps"])
    total_failed=sum(x["status"]=="failed" for v in viewport_results for x in v["steps"])
    errors=sum(len(v["javascript_errors"]) for v in viewport_results)
    failed_viewports=sum(v["status"]!="passed" for v in viewport_results)
    result={"schema_version":2,"generated_at":datetime.now(timezone.utc).isoformat(),"target":start,"scenario_file":str(scenario_file),
      "status":"passed" if failed_viewports==0 and len(viewport_results)==len(viewports) else "failed",
      "summary":{"viewports":len(viewports),"passed_viewports":len(viewports)-failed_viewports,"failed_viewports":failed_viewports,
        "steps_per_viewport":len(steps),"passed_steps":total_passed,"failed_steps":total_failed,"javascript_errors":errors},
      "viewports":viewport_results,"blocked_navigation":blocked,
      "safety":{"form_submission_supported":False,"submit_reset_controls_clickable":False,"external_navigation_blocked":True,"scenario_only":True},
      "approval":{"human_reviewed":False,"release_authorized":False},
      "limitations":["Each viewport is a fresh browser context; state is not shared between sizes.","Only explicitly declared steps are executed; selectors must be reviewed by the scenario author.","No submit/reset/file controls can be activated; no form is submitted.","Run only against local/staging with synthetic data. A scenario may still mutate application state through allowed clicks/fills.","A passing result proves only these steps in this Chromium run, not full product correctness, accessibility or visual quality."]}
    stem=Path(page_name or urlparse(start).path or "page").stem or "page"
    jp=out/f"{stem}.scenario-run.json"; mp=out/f"{stem}.scenario-run.md"
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Scenario matrix: {page_name or start}","",f"- Status: {result['status']}",f"- Viewports passed: {result['summary']['passed_viewports']}/{len(viewports)}",f"- Steps passed: {total_passed}",f"- Steps failed: {total_failed}",f"- JavaScript errors: {errors}",""]
    for view in viewport_results:
        lines.append(f"## {view['viewport']['name']} · {view['viewport']['width']}×{view['viewport']['height']} · {view['status'].upper()}")
        for item in view["steps"]: lines.append(f"- **{item['status'].upper()} · Step {item['step']} · {item['action']}** — {item.get('error','OK')}")
        for error in view["javascript_errors"]: lines.append(f"- JavaScript error: {error}")
        if view["navigation_error"]: lines.append(f"- Navigation error: {view['navigation_error']}")
        lines.append(f"- Screenshot: {view['screenshot'] or 'not captured'}")
        lines.append("")
    lines += ["Form submission is not supported. Review all viewport screenshots and reports; no release approval is granted."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    result["json_path"]=str(jp); result["markdown_path"]=str(mp)
    return result
