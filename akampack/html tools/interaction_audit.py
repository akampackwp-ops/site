"""Read-only browser interaction inventory and conservative reversible smoke probes."""
from __future__ import annotations
import json
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urljoin, urlparse

def collect_interaction_issues(inventory, probes, page_errors, navigation_error=None):
    issues=[]
    for link in inventory.get("links",[]):
        if link.get("visible") and not link.get("text"): issues.append({"severity":"warning","code":"link-no-detectable-name","element":link})
    for frag in inventory.get("fragments",[]):
        if not frag.get("exists"): issues.append({"severity":"error","code":"missing-fragment-target","element":frag})
    for trigger in inventory.get("modal_triggers",[]):
        if not trigger.get("exists"): issues.append({"severity":"error","code":"missing-modal-target","element":trigger})
    for gallery in inventory.get("galleries",[]):
        if gallery.get("images_without_alt"): issues.append({"severity":"error","code":"gallery-image-missing-alt","element":gallery})
    for control in inventory.get("controls",[]):
        if control.get("visible") and not control.get("disabled") and control.get("tabIndex",-1)<0:
            issues.append({"severity":"warning","code":"visible-control-not-keyboard-focusable","element":control})
    for item in probes:
        if item.get("kind")=="details" and (not item.get("changed") or not item.get("restored")):
            issues.append({"severity":"error","code":"details-toggle-probe-failed","element":item})
        if item.get("kind")=="tabs" and (not item.get("activated") or not item.get("panel_visible") or not item.get("restored")):
            issues.append({"severity":"error","code":"tab-activation-probe-failed","element":item})
        if item.get("kind")=="dialog" and item.get("probe")!="already-open" and (not item.get("opened") or not item.get("restored")):
            issues.append({"severity":"error","code":"dialog-open-close-probe-failed","element":item})
    if navigation_error: issues.append({"severity":"error","code":"navigation-failed","message":navigation_error})
    for error in page_errors: issues.append({"severity":"error","code":"javascript-runtime-error","message":error})
    return issues

def audit_interactions(target, output_dir, page_name=None, timeout_ms=30000):
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        raise SystemExit("Playwright is required. Install with: python -m pip install playwright && python -m playwright install chromium.") from exc
    value=str(target)
    parsed=urlparse(value)
    if parsed.scheme not in {"http","https","file"}:
        path=Path(value).expanduser().resolve()
        if not path.is_file(): raise SystemExit(f"Interaction audit target does not exist: {value}")
        value=path.as_uri()
    out=Path(output_dir); out.mkdir(parents=True,exist_ok=True)
    inventory_script=r"""
    () => {
      const visible=e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return r.width>0&&r.height>0&&s.visibility!=='hidden'&&s.display!=='none';};
      const name=e=>(e.innerText||e.getAttribute('aria-label')||e.getAttribute('title')||e.value||'').replace(/\s+/g,' ').trim().slice(0,160);
      const all=sel=>Array.from(document.querySelectorAll(sel));
      const links=all('a[href]').map(e=>({text:name(e),href:e.href,visible:visible(e),target:e.target||'',disabled:e.getAttribute('aria-disabled')==='true'}));
      const controls=all('button,input,select,textarea,[role=button],[role=menuitem],[role=tab],[role=checkbox],[role=switch]').map(e=>({tag:e.tagName.toLowerCase(),type:e.type||'',role:e.getAttribute('role')||'',name:name(e),visible:visible(e),disabled:!!e.disabled||e.getAttribute('aria-disabled')==='true',expanded:e.getAttribute('aria-expanded'),controls:e.getAttribute('aria-controls'),tabIndex:e.tabIndex}));
      const forms=all('form').map(f=>({action:f.action||location.href,method:(f.method||'get').toLowerCase(),fields:Array.from(f.elements).filter(e=>e.name).map(e=>({name:e.name,type:e.type||e.tagName.toLowerCase(),required:!!e.required,disabled:!!e.disabled}))}));
      const details=all('details').map(e=>({open:e.open,summary:e.querySelector('summary')?.innerText||''}));
      const modalTriggers=all('[data-open]').map(e=>({label:name(e),target:e.getAttribute('data-open'),exists:!!document.getElementById(e.getAttribute('data-open'))}));
      const dialogs=all('dialog').map(e=>({id:e.id||'',open:e.open,modal:e.matches(':modal')}));
      const galleries=all('[class*="__gallery"]').map(e=>({className:typeof e.className==='string'?e.className:'',images:e.querySelectorAll('img').length,images_without_alt:Array.from(e.querySelectorAll('img')).filter(img=>!img.hasAttribute('alt')||!img.getAttribute('alt').trim()).length,captions:e.querySelectorAll('figcaption').length}));
      const fragments=links.filter(x=>{try{const u=new URL(x.href);return u.origin===location.origin&&u.pathname===location.pathname&&u.hash;}catch(_){return false;}}).map(x=>({href:x.href,exists:!!document.getElementById(decodeURIComponent(new URL(x.href).hash.slice(1)))}));
      return {url:location.href,title:document.title,links,controls,forms,details,modal_triggers:modalTriggers,dialogs,galleries,fragments,
        focusableCount:all('a[href],button,input,select,textarea,[tabindex]:not([tabindex="-1"])').filter(visible).length};
    }"""
    probe_script=r"""
    () => {
      const results=[];
      for(const d of Array.from(document.querySelectorAll('details')).slice(0,30)){
        const before=d.open; d.open=!before; const changed=d.open!==before; d.open=before;
        results.push({kind:'details',summary:d.querySelector('summary')?.innerText||'',before,changed,restored:d.open===before});
      }
      for(const e of Array.from(document.querySelectorAll('[aria-expanded="true"],[aria-expanded="false"]')).slice(0,30)){
        const before=e.getAttribute('aria-expanded'),target=e.getAttribute('aria-controls');
        results.push({kind:'aria-expanded',tag:e.tagName.toLowerCase(),label:(e.innerText||e.getAttribute('aria-label')||'').trim().slice(0,100),before,controls:target,probe:'not-clicked'});
      }
      // Probe native dialogs only; custom modal triggers may start video or other side effects.
      for(const dialog of Array.from(document.querySelectorAll('dialog')).slice(0,20)){
        const before=dialog.open;
        if(before){results.push({kind:'dialog',id:dialog.id||'',before,probe:'already-open',restored:true});continue;}
        let opened=false,restored=false,error='';
        try{
          dialog.showModal();
          opened=dialog.open&&dialog.matches(':modal');
        }catch(e){error=String(e).slice(0,300);}
        try{
          if(dialog.open) dialog.close();
          restored=!dialog.open;
        }catch(e){error=error||String(e).slice(0,300);}
        results.push({kind:'dialog',id:dialog.id||'',before,opened,restored,error});
      }
      // Probe only native button-based tabs; never activate links, arbitrary buttons or forms.
      for(const root of Array.from(document.querySelectorAll('[data-tabs]')).slice(0,20)){
        const tabs=Array.from(root.querySelectorAll('button[role="tab"][aria-controls]'));
        if(!tabs.length) continue;
        const original=tabs.find(t=>t.getAttribute('aria-selected')==='true')||tabs[0];
        for(const tab of tabs){
          if(tab===original) continue;
          const panelId=tab.getAttribute('aria-controls');
          const panel=panelId?document.getElementById(panelId):null;
          tab.click();
          const activated=tab.getAttribute('aria-selected')==='true';
          const panelVisible=!!panel&&!panel.hidden&&getComputedStyle(panel).display!=='none';
          original.click();
          const restored=original.getAttribute('aria-selected')==='true'&&tabs.every(t=>t===original||t.getAttribute('aria-selected')!=='true');
          results.push({kind:'tabs',label:(tab.innerText||'').trim().slice(0,100),activated,panel_visible:panelVisible,restored});
        }
      }
      return results;
    }"""
    snapshots=[]
    with sync_playwright() as p:
        browser=p.chromium.launch(headless=True)
        try:
            page=browser.new_page()
            console=[]; errors=[]; failed=[]
            page.on("console",lambda m:console.append(m.text[:400]) if m.type=="error" else None)
            page.on("pageerror",lambda e:errors.append(str(e)[:800]))
            page.on("requestfailed",lambda r:failed.append({"url":r.url[:800],"failure":r.failure or "failed"}))
            nav_error=None
            try:
                page.goto(value,wait_until="domcontentloaded",timeout=timeout_ms)
                try: page.wait_for_load_state("networkidle",timeout=min(timeout_ms,5000))
                except Exception: pass
                inventory=page.evaluate(inventory_script)
                probes=page.evaluate(probe_script)
                # A keyboard traversal is observed, not used to activate controls or submit forms.
                focus=[]
                for _ in range(min(inventory.get("focusableCount",0),40)):
                    page.keyboard.press("Tab")
                    focus.append(page.evaluate("() => {const e=document.activeElement;return e?{tag:e.tagName.toLowerCase(),id:e.id||'',text:(e.innerText||e.getAttribute('aria-label')||'').trim().slice(0,100),visible:!!(e.getBoundingClientRect().width&&e.getBoundingClientRect().height)}:null}"))
            except Exception as exc:
                nav_error=str(exc)[:1200]; inventory={}; probes=[]; focus=[]
            snapshots.append({"inventory":inventory,"reversible_probes":probes,"keyboard_focus_sequence":focus,
                "console_errors":console[:100],"page_errors":errors[:100],"failed_requests":failed[:100],"navigation_error":nav_error})
        finally: browser.close()
    snap=snapshots[0]; inv=snap["inventory"]
    issues=collect_interaction_issues(inv,snap["reversible_probes"],snap["page_errors"],snap.get("navigation_error"))
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"target":value,
      "status":"interaction_observation_requires_human_review","inventory":inv,"reversible_probes":snap["reversible_probes"],
      "keyboard_focus_sequence":snap["keyboard_focus_sequence"],"console_errors":snap["console_errors"],
      "page_errors":snap["page_errors"],"failed_requests":snap["failed_requests"],"issues":issues,
      "summary":{"links":len(inv.get("links",[])),"controls":len(inv.get("controls",[])),"forms":len(inv.get("forms",[])),"modal_triggers":len(inv.get("modal_triggers",[])),"dialogs":len(inv.get("dialogs",[])),"galleries":len(inv.get("galleries",[])),
        "focusable_count":inv.get("focusableCount",0),"keyboard_steps_observed":len(snap["keyboard_focus_sequence"]),
        "errors":sum(x["severity"]=="error" for x in issues),"warnings":sum(x["severity"]=="warning" for x in issues)},
      "safety":{"forms_submitted":False,"native_tab_buttons_clicked":True,"arbitrary_buttons_clicked":False,"links_clicked":False,"external_links_opened":False,"details_state_restored":True,"tab_state_restored":True},
      "limitations":["This is a conservative smoke observation, not an end-to-end test suite.","Only native button[role=tab] controls inside data-tabs roots are clicked and restored; arbitrary buttons, links and forms are never activated or submitted.","Custom modal triggers are inventoried but not activated because they may start video or other side effects. Native dialog open/close is reversible. Gallery markup is inventoried without image activation. Keyboard focus order is sampled, not judged for correctness.","Contrast, computed accessible names, screen-reader output, async business logic and all responsive states require dedicated testing."],
      "approval":{"interaction_reviewed":False,"keyboard_accessibility_approved":False,"forms_approved":False,"release_authorized":False}}
    stem=Path(page_name or urlparse(value).path or "page").stem or "page"
    jp=out/f"{stem}.interaction-audit.json"; mp=out/f"{stem}.interaction-audit.md"
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Interaction audit: {page_name or value}","",f"- Links: {result['summary']['links']}",f"- Controls: {result['summary']['controls']}",f"- Forms: {result['summary']['forms']}",f"- Keyboard focus steps observed: {result['summary']['keyboard_steps_observed']}",f"- Errors: {result['summary']['errors']}",f"- Warnings: {result['summary']['warnings']}",""]
    for issue in issues: lines.append(f"- **{issue['severity'].upper()} · {issue['code']}** — {issue.get('message') or issue.get('element')}")
    lines += ["","## Safety","- No forms were submitted; no arbitrary buttons or links were activated.","- Native details elements were toggled and immediately restored.","- Only native button tabs inside data-tabs roots were clicked; the original tab selection was restored.","- Native dialogs were opened and closed where initially closed; custom data-open triggers were inventoried but never activated.","- Gallery images, alt text and captions were inventoried without clicking image links.","","Human review is required; this report does not grant release approval."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    result["json_path"]=str(jp); result["markdown_path"]=str(mp)
    return result
