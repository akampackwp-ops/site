"""Declarative, allow-listed browser scenarios. Destructive form submission is never supported."""
from __future__ import annotations
import json
from pathlib import Path
from urllib.parse import urlparse
from datetime import datetime, timezone

ALLOWED={"click","fill","check","uncheck","select_option","expect_visible","expect_hidden","expect_text","expect_attribute","wait_for"}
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
        if not isinstance(selector,str) or not selector.strip() or len(selector)>500:
            raise ValueError(f"Step {index}: a non-empty CSS selector is required.")
        if action in {"fill","select_option"} and not isinstance(step.get("value"),str):
            raise ValueError(f"Step {index}: action {action} requires a string value.")
        if action in {"expect_text","expect_attribute"} and not isinstance(step.get("expected"),str):
            raise ValueError(f"Step {index}: action {action} requires expected string.")
        if action=="expect_attribute" and not isinstance(step.get("attribute"),str):
            raise ValueError(f"Step {index}: expect_attribute requires attribute.")
        if action=="wait_for" and not isinstance(step.get("state","visible"),str):
            raise ValueError(f"Step {index}: wait_for state must be a string.")
        if action in {"click","check","uncheck"} and step.get("allow_navigation",False):
            raise ValueError(f"Step {index}: navigation-triggering actions are not permitted.")
        validated.append(dict(step))
    if data.get("allow_form_submit") or data.get("allow_external_navigation"):
        raise ValueError("Form submission and external navigation are prohibited.")
    return validated

def run_scenarios(target, scenario_path, output_dir, page_name=None, timeout_ms=8000):
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        raise SystemExit("Playwright is required. Install with: python -m pip install playwright && python -m playwright install chromium.") from exc
    scenario_file=Path(scenario_path).expanduser().resolve()
    if not scenario_file.is_file(): raise SystemExit(f"Scenario file not found: {scenario_file}")
    try: data=json.loads(scenario_file.read_text(encoding="utf-8-sig"))
    except (OSError,json.JSONDecodeError) as exc: raise SystemExit(f"Cannot read scenario JSON: {exc}") from exc
    try: steps=validate_scenario(data)
    except ValueError as exc: raise SystemExit(str(exc)) from exc
    start=str(target); parsed=urlparse(start)
    if parsed.scheme not in {"http","https","file"}:
        p=Path(start).expanduser().resolve()
        if not p.is_file(): raise SystemExit(f"Target does not exist: {start}")
        start=p.as_uri()
    origin=urlparse(start)
    results=[]; page_errors=[]; console_errors=[]; blocked=[]
    with sync_playwright() as p:
        browser=p.chromium.launch(headless=True)
        try:
            context=browser.new_context()
            page=context.new_page()
            page.set_default_timeout(timeout_ms)
            page.on("pageerror",lambda e:page_errors.append(str(e)[:600]))
            page.on("console",lambda m:console_errors.append(m.text[:400]) if m.type=="error" else None)
            def guard(route):
                req=urlparse(route.request.url)
                if req.scheme not in {"http","https","file","data","blob"}:
                    blocked.append({"url":route.request.url,"reason":"unsupported-scheme"}); route.abort(); return
                if req.scheme in {"http","https"} and (req.scheme,req.netloc)!=(origin.scheme,origin.netloc):
                    # Allow subresources but do not allow navigation/popups to leave the test origin.
                    if route.request.is_navigation_request():
                        blocked.append({"url":route.request.url,"reason":"cross-origin-navigation"}); route.abort(); return
                route.continue_()
            page.route("**/*",guard)
            page.goto(start,wait_until="domcontentloaded",timeout=timeout_ms)
            for i,step in enumerate(steps,1):
                action=step["action"]; selector=step["selector"]; locator=page.locator(selector).first
                item={"step":i,"action":action,"selector":selector,"status":"passed"}
                try:
                    if action=="click":
                        if locator.evaluate("(e)=>e.closest('form') && (e.type==='submit'||e.tagName==='BUTTON'&&(!e.type||e.type==='submit'))"):
                            raise ValueError("Clicking submit controls is prohibited.")
                        before=page.url
                        locator.click()
                        if page.url!=before and urlparse(page.url).netloc!=origin.netloc:
                            raise ValueError("Scenario navigated away from the original origin.")
                    elif action=="fill":
                        if locator.evaluate("(e)=>!['INPUT','TEXTAREA'].includes(e.tagName)||['submit','button','file','image','reset'].includes(e.type)"):
                            raise ValueError("fill is limited to text-like input and textarea elements.")
                        locator.fill(step["value"])
                    elif action in {"check","uncheck"}:
                        locator.check() if action=="check" else locator.uncheck()
                    elif action=="select_option": locator.select_option(label=step["value"])
                    elif action=="expect_visible": locator.wait_for(state="visible")
                    elif action=="expect_hidden": locator.wait_for(state="hidden")
                    elif action=="expect_text":
                        actual=locator.inner_text()
                        item["actual"]=actual[:500]
                        if step["expected"] not in actual: raise AssertionError(f"Expected text not found: {step['expected']}")
                    elif action=="expect_attribute":
                        actual=locator.get_attribute(step["attribute"]); item["actual"]=actual
                        if actual!=step["expected"]: raise AssertionError(f"Expected {step['attribute']}={step['expected']!r}; got {actual!r}")
                    elif action=="wait_for": locator.wait_for(state=step.get("state","visible"))
                except Exception as exc:
                    item["status"]="failed"; item["error"]=str(exc)[:1000]
                results.append(item)
                if item["status"]=="failed": break
            try: page.screenshot(path=str(Path(output_dir)/f"{Path(page_name or 'page').stem}.scenario.png"),full_page=True)
            except Exception: pass
        finally: browser.close()
    passed=sum(x["status"]=="passed" for x in results); failed=sum(x["status"]=="failed" for x in results)
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"target":start,
      "scenario_file":str(scenario_file),"status":"passed" if failed==0 and len(results)==len(steps) and not page_errors else "failed",
      "summary":{"steps_defined":len(steps),"steps_run":len(results),"passed":passed,"failed":failed,"javascript_errors":len(page_errors)},
      "steps":results,"javascript_errors":page_errors,"console_errors":console_errors,"blocked_navigation":blocked,
      "safety":{"form_submission_supported":False,"submit_controls_clickable":False,"external_navigation_blocked":True,"scenario_only":True},
      "approval":{"human_reviewed":False,"release_authorized":False},
      "limitations":["Only explicitly declared steps are executed; selectors must be reviewed by the scenario author.","No submit/reset/file controls can be activated; no form is submitted.","This runner is not a security boundary and should run only against a local/staging test environment with synthetic data.","A passing scenario proves only these steps in this browser run, not full product correctness or accessibility."]}
    out=Path(output_dir); out.mkdir(parents=True,exist_ok=True); stem=Path(page_name or urlparse(start).path or "page").stem or "page"
    jp=out/f"{stem}.scenario-run.json"; mp=out/f"{stem}.scenario-run.md"
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Scenario run: {page_name or start}","",f"- Status: {result['status']}",f"- Steps: {passed}/{len(steps)} passed",f"- JavaScript errors: {len(page_errors)}",""]
    lines += [f"- **{x['status'].upper()} · Step {x['step']} · {x['action']}** — {x.get('error','OK')}" for x in results]
    lines += ["","Form submission is not supported. Review the report and screenshot; no release approval is granted."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    result["json_path"]=str(jp); result["markdown_path"]=str(mp)
    return result
