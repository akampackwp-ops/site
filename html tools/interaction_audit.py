"""Read-only browser interaction inventory and conservative reversible smoke probes."""
from __future__ import annotations
import json
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urljoin, urlparse

def summarize_interaction_dependencies(inventory):
    """Build an observed DOM interaction graph from explicit semantic relationships."""
    nodes = {}
    edges = []

    def add_node(node_id, kind, label="", details=None):
        if not node_id:
            return
        current = nodes.setdefault(node_id, {"id": node_id, "kind": kind, "label": label, "details": details or {}})
        if not current.get("label") and label:
            current["label"] = label
        return node_id

    def add_edge(source, target, relation, evidence):
        if source and target:
            edges.append({"from": source, "to": target, "relation": relation, "evidence": evidence})

    data_attribute_contracts = {}
    for index, element in enumerate(inventory.get("data_attribute_elements", [])):
        element_id = element.get("id") or "data-element:" + str(index) + ":" + element.get("tag", "")
        contexts = element.get("contexts", [])
        add_node(element_id, "data-attribute-element", element.get("tag", ""), {
            "classes": element.get("classes", []), "contexts": contexts
        })
        for attribute in element.get("attributes", []):
            data_attribute_contracts.setdefault(attribute, {"count": 0, "contexts": set(), "elements": []})
            entry = data_attribute_contracts[attribute]
            entry["count"] += 1
            entry["contexts"].update(contexts)
            if len(entry["elements"]) < 20:
                entry["elements"].append(element_id)
            attribute_id = "data-attribute:" + attribute
            add_node(attribute_id, "data-attribute", attribute)
            add_edge(element_id, attribute_id, "declares-data-attribute", "observed HTML attribute name")
    data_attribute_contracts = {
        key: {"count": value["count"], "contexts": sorted(value["contexts"]), "elements": value["elements"]}
        for key, value in sorted(data_attribute_contracts.items())
    }

    controls = inventory.get("controls", [])
    for index, control in enumerate(controls):
        node_id = control.get("id") or "control:" + str(index) + ":" + "|".join(
            [str(control.get("tag", "")), str(control.get("role", "")), str(control.get("name", ""))]
        )
        add_node(node_id, "control", control.get("name", ""), {
            "tag": control.get("tag", ""), "role": control.get("role", ""),
            "visible": control.get("visible"), "disabled": control.get("disabled"),
            "tabIndex": control.get("tabIndex")
        })
        target = control.get("controls")
        if target:
            add_node("element:" + str(target), "controlled-element", target)
            add_edge(node_id, "element:" + str(target), "aria-controls", "aria-controls attribute")
    for index, form in enumerate(inventory.get("forms", [])):
        form_id = form.get("id") or "form:" + str(index) + ":" + str(form.get("action", ""))
        add_node(form_id, "form", form.get("name") or form.get("action", ""), {
            "action": form.get("action", ""), "method": form.get("method", "get")
        })
        for field in form.get("fields", []):
            field_id = "form-field:" + form_id + ":" + str(field.get("name", ""))
            add_node(field_id, "form-field", field.get("name", ""), {
                "type": field.get("type", ""), "required": field.get("required"),
                "disabled": field.get("disabled")
            })
            add_edge(form_id, field_id, "contains-field", "form.elements inventory")
    for index, trigger in enumerate(inventory.get("modal_triggers", [])):
        trigger_id = "modal-trigger:" + str(index) + ":" + str(trigger.get("target", ""))
        target_id = "element:" + str(trigger.get("target", ""))
        add_node(trigger_id, "modal-trigger", trigger.get("label", ""))
        if trigger.get("target"):
            add_node(target_id, "modal-target", trigger.get("target"))
            add_edge(trigger_id, target_id, "opens-target", "data-open attribute")
    for index, dialog in enumerate(inventory.get("dialogs", [])):
        dialog_id = "dialog:" + str(dialog.get("id") or index)
        add_node(dialog_id, "dialog", dialog.get("id", ""), {
            "open": dialog.get("open"), "modal": dialog.get("modal")
        })
    for index, gallery in enumerate(inventory.get("galleries", [])):
        gallery_id = "gallery:" + str(index) + ":" + str(gallery.get("className", ""))
        add_node(gallery_id, "gallery", gallery.get("className", ""), {
            "images": gallery.get("images", 0), "images_without_alt": gallery.get("images_without_alt", 0),
            "captions": gallery.get("captions", 0)
        })
    for index, detail in enumerate(inventory.get("details", [])):
        detail_id = "details:" + str(index)
        add_node(detail_id, "details", detail.get("summary", ""), {"open": detail.get("open")})
    for index, link in enumerate(inventory.get("links", [])):
        href = str(link.get("href", ""))
        if href.startswith("#") and len(href) > 1:
            target = "element:" + href[1:]
            add_node("link:" + str(index), "fragment-link", link.get("text", ""), {"href": href})
            add_node(target, "fragment-target", href[1:])
            add_edge("link:" + str(index), target, "fragment-navigation", "same-page fragment href")
    target_counts = {}
    for edge in edges:
        target_counts[edge["to"]] = target_counts.get(edge["to"], 0) + 1
    shared_targets = [
        {"target": target, "reference_count": count,
         "relations": sorted({edge["relation"] for edge in edges if edge["to"] == target})}
        for target, count in target_counts.items() if count > 1
    ]
    relation_counts = {}
    for edge in edges:
        relation_counts[edge["relation"]] = relation_counts.get(edge["relation"], 0) + 1
    return {
        "nodes": sorted(nodes.values(), key=lambda item: item["id"]),
        "edges": sorted(edges, key=lambda item: (item["from"], item["relation"], item["to"])),
        "shared_targets": sorted(shared_targets, key=lambda item: (-item["reference_count"], item["target"])),
        "data_attribute_contracts": data_attribute_contracts,
        "relation_counts": dict(sorted(relation_counts.items())),
        "limitations": [
            "Only explicit DOM relationships exposed by attributes and the interaction inventory are represented.",
            "Runtime event listeners, dynamically attached handlers, framework component ownership and JavaScript import graphs are not inferred.",
            "A graph edge documents a declared relationship; it does not prove that the interaction works. Use reversible probes and end-to-end tests for behavior."
        ]
    }



def _form_label_geometry_issues(form):
    issues = []
    for field in form.get("fields", []):
        if not field.get("visible") or field.get("disabled"):
            continue
        control = field.get("visualRect") or {}
        try:
            cx, cy = float(control["x"]), float(control["y"])
            cw, ch = float(control["width"]), float(control["height"])
        except (KeyError, TypeError, ValueError):
            continue
        if cw <= 0 or ch <= 0:
            continue
        for label in field.get("labelGeometry", []):
            if not label.get("visible") or label.get("containsControl"):
                continue
            rect = label.get("rect") or {}
            try:
                lx, ly = float(rect["x"]), float(rect["y"])
                lw, lh = float(rect["width"]), float(rect["height"])
            except (KeyError, TypeError, ValueError):
                continue
            if lw <= 0 or lh <= 0:
                continue
            overlap_w = max(0.0, min(cx + cw, lx + lw) - max(cx, lx))
            overlap_h = max(0.0, min(cy + ch, ly + lh) - max(cy, ly))
            if overlap_w > 1 and overlap_h > 1:
                issues.append({"severity":"warning","code":"form-label-control-visual-overlap",
                    "element":field,"label":label,"overlap_width":round(overlap_w, 1),
                    "overlap_height":round(overlap_h, 1)})
                continue
            horizontal_gap = max(0.0, max(cx - (lx + lw), lx - (cx + cw)))
            vertical_gap = max(0.0, max(cy - (ly + lh), ly - (cy + ch)))
            distance = (horizontal_gap ** 2 + vertical_gap ** 2) ** 0.5
            if distance > 48:
                issues.append({"severity":"warning","code":"form-label-control-large-visual-gap",
                    "element":field,"label":label,"gap_px":round(distance, 1),
                    "horizontal_gap_px":round(horizontal_gap, 1),"vertical_gap_px":round(vertical_gap, 1)})
    return issues


def collect_interaction_issues(inventory, probes, page_errors, navigation_error=None, focus_sequence=None):
    issues=[]
    for link in inventory.get("links",[]):
        if link.get("visible") and not link.get("text"): issues.append({"severity":"warning","code":"link-no-detectable-name","element":link})
    for frag in inventory.get("fragments",[]):
        if not frag.get("exists"): issues.append({"severity":"error","code":"missing-fragment-target","element":frag})
    for trigger in inventory.get("modal_triggers",[]):
        if not trigger.get("exists"): issues.append({"severity":"error","code":"missing-modal-target","element":trigger})
    for group in inventory.get("tab_groups", []):
        if not group.get("tabs"):
            issues.append({"severity":"warning","code":"tab-group-without-tabs","element":group})
        for tab in group.get("tabs", []):
            if not tab.get("controls"):
                issues.append({"severity":"error","code":"tab-without-panel-reference","element":tab})
            elif not tab.get("panel_exists"):
                issues.append({"severity":"error","code":"tab-panel-target-missing","element":tab})
        if group.get("tabs") and not any(tab.get("selected") for tab in group["tabs"]):
            issues.append({"severity":"warning","code":"tab-group-without-selected-tab","element":group})
    for form in inventory.get("forms", []):
        issues.extend(_form_label_geometry_issues(form))
        form_fields = [field for field in form.get("fields", []) if field.get("visible") and not field.get("disabled") and field.get("tabIndex", 0) >= 0]
        if focus_sequence is not None and inventory.get("focusableCount", 0) <= 40:
            form_focus = [item for item in focus_sequence if item and ((form.get("id") and item.get("formId") == form.get("id")) or (not form.get("id") and item.get("formIndex") == form.get("index")))]
            reached_ids = {item.get("id") for item in form_focus if item.get("id")}
            reached_names = {(item.get("name"), item.get("type")) for item in form_focus if item.get("name")}
            seen_groups = set()
            for field in form_fields:
                group_key = (field.get("type"), field.get("name"))
                if field.get("type") in {"radio"} and field.get("name"):
                    if group_key in seen_groups:
                        continue
                    seen_groups.add(group_key)
                    peers = [candidate for candidate in form_fields if (candidate.get("type"), candidate.get("name")) == group_key]
                    found = any((candidate.get("id") and candidate.get("id") in reached_ids) or ((candidate.get("name"), candidate.get("type")) in reached_names) for candidate in peers)
                else:
                    found = (field.get("id") and field.get("id") in reached_ids) or ((field.get("name"), field.get("type")) in reached_names)
                if not found and (field.get("id") or field.get("name")):
                    issues.append({"severity":"warning","code":"form-control-not-seen-in-tab-traversal","form":form.get("id") or form.get("index"),"element":field})
            ordered_focus = [item for item in form_focus if item.get("documentIndex") is not None and item.get("tabIndex", 0) == 0]
            for previous, current in zip(ordered_focus, ordered_focus[1:]):
                if current["documentIndex"] < previous["documentIndex"]:
                    issues.append({"severity":"warning","code":"form-tab-order-differs-from-dom-order","form":form.get("id") or form.get("index"),"previous":previous,"current":current})
        for field in form.get("fields", []):
            if field.get("visible") and not field.get("disabled") and field.get("required") and not field.get("hasAccessibleName"):
                issues.append({"severity":"error","code":"required-form-control-no-accessible-name","form":form.get("id") or form.get("index"),"element":field})
            elif field.get("visible") and not field.get("disabled") and not field.get("hasAccessibleName"):
                issues.append({"severity":"error","code":"form-control-no-accessible-name","form":form.get("id") or form.get("index"),"element":field})
            if field.get("visible") and not field.get("disabled"):
                for reference in field.get("ariaDescribedbyTargets", []):
                    if reference.get("exists") is False:
                        issues.append({"severity":"error","code":"aria-describedby-target-missing","form":form.get("id") or form.get("index"),"element":field,"target":reference.get("id")})
                    elif reference.get("exists") and not reference.get("text"):
                        issues.append({"severity":"warning","code":"aria-describedby-target-empty","form":form.get("id") or form.get("index"),"element":field,"target":reference.get("id")})
            if field.get("visible") and not field.get("disabled") and field.get("ariaInvalid") == "true" and field.get("valid") is True:
                issues.append({"severity":"info","code":"form-control-aria-invalid-but-native-valid","form":form.get("id") or form.get("index"),"element":field})
            if field.get("visible") and not field.get("disabled") and field.get("ariaInvalid") == "true":
                error_ref = field.get("ariaErrormessageTarget")
                described = field.get("ariaDescribedbyTargets", [])
                if field.get("ariaErrormessage") and error_ref is False:
                    issues.append({"severity":"error","code":"aria-errormessage-target-missing","form":form.get("id") or form.get("index"),"element":field})
                useful_error = bool(field.get("ariaErrormessageText")) or any(item.get("text") for item in described if item.get("exists"))
                if not useful_error:
                    issues.append({"severity":"warning","code":"invalid-form-control-without-associated-text","form":form.get("id") or form.get("index"),"element":field})
                elif field.get("ariaErrormessage") and error_ref is True and not field.get("ariaErrormessageText"):
                    issues.append({"severity":"warning","code":"aria-errormessage-target-without-text","form":form.get("id") or form.get("index"),"element":field})
    for form in inventory.get("forms", []):
        grouped = {}
        for field in form.get("fields", []):
            if field.get("visible") and not field.get("disabled") and field.get("type") in {"radio", "checkbox"} and field.get("name"):
                grouped.setdefault((field.get("type"), field.get("name")), []).append(field)
        for (kind, group_name), fields in grouped.items():
            if len(fields) < 2:
                continue
            fieldsets = {field.get("fieldsetId") for field in fields if field.get("fieldsetId")}
            legends = {field.get("fieldsetLegend") for field in fields if field.get("fieldsetLegend")}
            if len(fieldsets) != 1 or not fieldsets:
                issues.append({"severity":"warning","code":"related-choice-controls-without-fieldset","form":form.get("id") or form.get("index"),"group_type":kind,"group_name":group_name,"element_count":len(fields)})
            elif not legends:
                issues.append({"severity":"warning","code":"choice-fieldset-without-legend","form":form.get("id") or form.get("index"),"group_type":kind,"group_name":group_name,"fieldset_id":next(iter(fieldsets)),"element_count":len(fields)})
        for group in form.get("fieldsetGroups", []):
            if group.get("visible") and group.get("controlCount", 0) and not group.get("hasLegend"):
                issues.append({"severity":"warning","code":"fieldset-without-legend","form":form.get("id") or form.get("index"),"element":group})
        for group in form.get("semanticGroups", []):
            if not group.get("visible") or not group.get("controlCount"):
                continue
            if not group.get("accessibleName"):
                severity = "error" if group.get("role") == "radiogroup" else "warning"
                issues.append({"severity":severity,"code":"semantic-form-group-no-accessible-name","form":form.get("id") or form.get("index"),"element":group})
        current_steps = [item for item in form.get("stepIndicators", []) if item.get("visible") and item.get("ariaCurrent") == "step"]
        if len(current_steps) > 1:
            issues.append({"severity":"warning","code":"multiple-current-form-steps","form":form.get("id") or form.get("index"),"element_count":len(current_steps)})
        for indicator in form.get("stepIndicators", []):
            if not indicator.get("visible") or indicator.get("role") != "progressbar":
                continue
            if not indicator.get("accessibleName"):
                issues.append({"severity":"error","code":"form-progressbar-no-accessible-name","form":form.get("id") or form.get("index"),"element":indicator})
            now, minimum, maximum = indicator.get("valueNow"), indicator.get("valueMin", 0), indicator.get("valueMax", 100)
            if now is not None and (minimum > maximum or now < minimum or now > maximum):
                issues.append({"severity":"error","code":"form-progressbar-value-out-of-range","form":form.get("id") or form.get("index"),"element":indicator})
        invalid_fields = [field for field in form.get("fields", []) if field.get("visible") and not field.get("disabled") and field.get("ariaInvalid") == "true"]
        for summary in form.get("errorSummaries", []):
            if not summary.get("text"):
                continue
            linked_ids = set(summary.get("linkedFieldIds", []))
            if not linked_ids:
                issues.append({"severity":"warning","code":"form-error-summary-without-field-links","form":form.get("id") or form.get("index"),"element":summary})
            for target in summary.get("missingTargets", []):
                issues.append({"severity":"error","code":"form-error-summary-link-target-missing","form":form.get("id") or form.get("index"),"element":summary,"target":target})
            for target in summary.get("outsideFormTargets", []):
                issues.append({"severity":"error","code":"form-error-summary-link-outside-form","form":form.get("id") or form.get("index"),"element":summary,"target":target})
            for field in invalid_fields:
                if field.get("id") and linked_ids and field["id"] not in linked_ids:
                    issues.append({"severity":"warning","code":"invalid-field-not-linked-from-error-summary","form":form.get("id") or form.get("index"),"element":field,"summary":summary.get("id") or summary.get("kind")})
    for gallery in inventory.get("galleries",[]):
        if gallery.get("images_without_alt"): issues.append({"severity":"error","code":"gallery-image-missing-alt","element":gallery})
    for control in inventory.get("controls",[]):
        if control.get("visible") and not control.get("disabled") and control.get("tabIndex",-1)<0:
            issues.append({"severity":"warning","code":"visible-control-not-keyboard-focusable","element":control})
        if control.get("controls") and control.get("controls_target_exists") is False:
            issues.append({"severity":"error","code":"aria-controls-target-missing","element":control})
        if control.get("expanded") in {"true", "false"} and not control.get("controls"):
            issues.append({"severity":"warning","code":"expanded-control-without-target-reference","element":control})
        if str(control.get("haspopup", "")).lower() == "menu" and control.get("controls_target_exists") and control.get("controls_target_role") != "menu":
            issues.append({"severity":"warning","code":"menu-popup-target-role-mismatch","element":control})
    for item in probes:
        if item.get("kind")=="details" and (not item.get("changed") or not item.get("restored")):
            issues.append({"severity":"error","code":"details-toggle-probe-failed","element":item})
        if item.get("kind")=="tabs" and (not item.get("activated") or not item.get("panel_visible") or not item.get("restored")):
            issues.append({"severity":"error","code":"tab-activation-probe-failed","element":item})
        if item.get("kind")=="dialog" and item.get("probe")!="already-open" and (not item.get("opened") or not item.get("restored")):
            issues.append({"severity":"error","code":"dialog-open-close-probe-failed","element":item})
    if focus_sequence is not None:
        previous_identity = None
        repeated_count = 0
        for step, item in enumerate(focus_sequence):
            if not item:
                continue
            identity = (item.get("tag"), item.get("id"), item.get("text"))
            if identity == previous_identity:
                repeated_count += 1
            else:
                previous_identity = identity
                repeated_count = 1
            if repeated_count == 2:
                issues.append({"severity":"warning","code":"keyboard-focus-stalled","step":step + 1,"element":item})
        reached = {item.get("id") for item in focus_sequence if item and item.get("id")}
        reached_text = {item.get("text") for item in focus_sequence if item and item.get("text")}
        for control in inventory.get("controls", []):
            if str(control.get("haspopup", "")).lower() == "menu" and control.get("visible") and not control.get("disabled"):
                if control.get("id") and control["id"] not in reached:
                    issues.append({"severity":"warning","code":"menu-trigger-not-seen-in-tab-traversal","element":control})
                elif not control.get("id") and control.get("name") and control["name"] not in reached_text:
                    issues.append({"severity":"info","code":"menu-trigger-not-identifiable-in-tab-traversal","element":control})
    for element in inventory.get("positiveTabindexElements", []):
        issues.append({"severity":"warning","code":"positive-tabindex-in-document","element":element})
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
      const controls=all('button,input,select,textarea,[role=button],[role=menuitem],[role=tab],[role=checkbox],[role=switch],[aria-haspopup]').map(e=>{const target=e.getAttribute('aria-controls'),targetElement=target?document.getElementById(target):null;return {id:e.id||'',tag:e.tagName.toLowerCase(),type:e.type||'',role:e.getAttribute('role')||'',name:name(e),visible:visible(e),disabled:!!e.disabled||e.getAttribute('aria-disabled')==='true',expanded:e.getAttribute('aria-expanded'),haspopup:e.getAttribute('aria-haspopup'),controls:target,controls_target_exists:!!targetElement,controls_target_role:targetElement?.getAttribute('role')||'',controls_target_visible:!!(targetElement&&visible(targetElement)),tabIndex:e.tabIndex};});
      const forms=all('form').map((f,formIndex)=>({id:f.id||'',index:formIndex,action:f.action||location.href,method:(f.method||'get').toLowerCase(),fieldsetGroups:Array.from(f.querySelectorAll('fieldset')).map((set,groupIndex)=>({id:set.id||'',index:groupIndex,legend:(set.querySelector(':scope > legend')?.innerText||set.querySelector(':scope > legend')?.textContent||'').replace(/\\s+/g,' ').trim().slice(0,160),hasLegend:!!set.querySelector(':scope > legend'),visible:visible(set),controlCount:Array.from(set.elements||[]).filter(e=>['input','select','textarea'].includes(e.tagName.toLowerCase())&&e.type!=='hidden').length})),semanticGroups:Array.from(f.querySelectorAll('[role="group"],[role="radiogroup"]')).map((group,groupIndex)=>({id:group.id||'',index:groupIndex,role:group.getAttribute('role')||'',ariaLabel:group.getAttribute('aria-label')||'',ariaLabelledby:group.getAttribute('aria-labelledby')||'',labelledbyText:(group.getAttribute('aria-labelledby')||'').split(/\\s+/).filter(Boolean).map(id=>document.getElementById(id)?.innerText||document.getElementById(id)?.textContent||'').join(' ').replace(/\\s+/g,' ').trim().slice(0,160),accessibleName:!!((group.getAttribute('aria-label')||'').trim()||(group.getAttribute('aria-labelledby')||'').split(/\\s+/).some(id=>(document.getElementById(id)?.innerText||document.getElementById(id)?.textContent||'').trim())),visible:visible(group),controlCount:group.querySelectorAll('input,select,textarea,button,[role="radio"],[role="checkbox"]').length})).slice(0,100),stepIndicators:Array.from(f.querySelectorAll('[aria-current="step"],[role="progressbar"]')).map((e)=>({id:e.id||'',role:e.getAttribute('role')||'',ariaCurrent:e.getAttribute('aria-current')||'',ariaLabel:e.getAttribute('aria-label')||'',ariaLabelledby:e.getAttribute('aria-labelledby')||'',accessibleName:!!((e.getAttribute('aria-label')||'').trim()||(e.getAttribute('aria-labelledby')||'').split(/\\s+/).some(id=>(document.getElementById(id)?.innerText||document.getElementById(id)?.textContent||'').trim())),valueNow:e.hasAttribute('aria-valuenow')?Number(e.getAttribute('aria-valuenow')):null,valueMin:e.hasAttribute('aria-valuemin')?Number(e.getAttribute('aria-valuemin')):0,valueMax:e.hasAttribute('aria-valuemax')?Number(e.getAttribute('aria-valuemax')):100,valueText:e.getAttribute('aria-valuetext')||'',visible:visible(e)})).slice(0,30),errorSummaries:Array.from(f.querySelectorAll('[role="alert"],[aria-live],[data-error-summary],.error-summary,.form-errors')).map((e)=>({id:e.id||'',kind:e.getAttribute('role')||e.getAttribute('aria-live')||'error-summary',visible:visible(e),text:(e.innerText||e.textContent||'').replace(/\\s+/g,' ').trim().slice(0,300),links:Array.from(e.querySelectorAll('a[href^="#"]')).map(a=>a.getAttribute('href').slice(1)).filter(Boolean),linkedFieldIds:Array.from(e.querySelectorAll('a[href^="#"]')).map(a=>a.getAttribute('href').slice(1)).filter(id=>{const target=document.getElementById(id);return !!target&&f.contains(target)}),missingTargets:Array.from(e.querySelectorAll('a[href^="#"]')).map(a=>a.getAttribute('href').slice(1)).filter(id=>!document.getElementById(id)),outsideFormTargets:Array.from(e.querySelectorAll('a[href^="#"]')).map(a=>a.getAttribute('href').slice(1)).filter(id=>{const target=document.getElementById(id);return !!target&&!f.contains(target)})})).slice(0,20),fields:Array.from(f.elements).filter(e=>['input','select','textarea','button'].includes(e.tagName.toLowerCase())&&e.type!=='hidden').map((e,fieldIndex)=>({id:e.id||'',name:e.name||'',type:e.type||e.tagName.toLowerCase(),tag:e.tagName.toLowerCase(),documentIndex:Array.prototype.indexOf.call(document.querySelectorAll('*'),e),fieldsetId:e.closest('fieldset')?.id||'',fieldsetLegend:(e.closest('fieldset')?.querySelector(':scope > legend')?.innerText||e.closest('fieldset')?.querySelector(':scope > legend')?.textContent||'').replace(/\\s+/g,' ').trim().slice(0,160),fieldsetHasLegend:!!e.closest('fieldset')?.querySelector(':scope > legend'),required:!!e.required,disabled:!!e.disabled,visible:visible(e),tabIndex:e.tabIndex,autocomplete:e.getAttribute('autocomplete')||'',ariaInvalid:e.getAttribute('aria-invalid')||'',ariaLabel:e.getAttribute('aria-label')||'',ariaLabelledby:e.getAttribute('aria-labelledby')||'',labelCount:e.labels?.length||0,labelText:Array.from(e.labels||[]).map(l=>name(l)).filter(Boolean).join(' ').slice(0,160),visualRect:(()=>{const r=e.getBoundingClientRect();return {x:Math.round(r.x),y:Math.round(r.y),width:Math.round(r.width),height:Math.round(r.height)}})(),labelGeometry:Array.from(e.labels||[]).map(label=>{const r=label.getBoundingClientRect(),field=e.getBoundingClientRect();const verticalOverlap=r.bottom>field.top&&r.top<field.bottom;return {text:name(label),rect:{x:Math.round(r.x),y:Math.round(r.y),width:Math.round(r.width),height:Math.round(r.height)},placement:verticalOverlap?'same-row-or-overlapping':r.bottom<=field.top?'above':'below',containsControl:label.contains(e),visible:visible(label)}}).slice(0,5),ariaLabelledbyText:(e.getAttribute('aria-labelledby')||'').split(/\\s+/).filter(Boolean).map(id=>document.getElementById(id)?.innerText||document.getElementById(id)?.textContent||'').join(' ').replace(/\\s+/g,' ').trim().slice(0,160),hasAccessibleName:!!((e.getAttribute('aria-label')||'').trim()||Array.from(e.labels||[]).some(label=>name(label))||(e.getAttribute('aria-labelledby')||'').split(/\\s+/).filter(Boolean).some(id=>(document.getElementById(id)?.innerText||document.getElementById(id)?.textContent||'').trim())),ariaDescribedby:(e.getAttribute('aria-describedby')||'').trim(),ariaDescribedbyTargets:(e.getAttribute('aria-describedby')||'').split(/\\s+/).filter(Boolean).map(id=>{const target=document.getElementById(id);return {id,exists:!!target,visible:!!(target&&visible(target)),text:(target?.innerText||target?.textContent||'').replace(/\\s+/g,' ').trim().slice(0,160)}}),ariaErrormessage:e.getAttribute('aria-errormessage')||'',ariaErrormessageTarget: e.hasAttribute('aria-errormessage')?!!document.getElementById(e.getAttribute('aria-errormessage')):null,ariaErrormessageText:(document.getElementById(e.getAttribute('aria-errormessage'))?.innerText||document.getElementById(e.getAttribute('aria-errormessage'))?.textContent||'').replace(/\\s+/g,' ').trim().slice(0,160),validity:e.validity?{valueMissing:e.validity.valueMissing,typeMismatch:e.validity.typeMismatch,patternMismatch:e.validity.patternMismatch,tooShort:e.validity.tooShort,tooLong:e.validity.tooLong,rangeUnderflow:e.validity.rangeUnderflow,rangeOverflow:e.validity.rangeOverflow,stepMismatch:e.validity.stepMismatch,badInput:e.validity.badInput,customError:e.validity.customError}:{},willValidate:!!e.willValidate,valid:!e.willValidate||e.validity.valid,fieldIndex}))}));
      const details=all('details').map(e=>({open:e.open,summary:e.querySelector('summary')?.innerText||''}));
      const modalTriggers=all('[data-open]').map(e=>({label:name(e),target:e.getAttribute('data-open'),exists:!!document.getElementById(e.getAttribute('data-open'))}));
      const dialogs=all('dialog').map(e=>({id:e.id||'',open:e.open,modal:e.matches(':modal')}));
      const galleries=all('[class*="__gallery"]').map(e=>({className:typeof e.className==='string'?e.className:'',images:e.querySelectorAll('img').length,images_without_alt:Array.from(e.querySelectorAll('img')).filter(img=>!img.hasAttribute('alt')||!img.getAttribute('alt').trim()).length,captions:e.querySelectorAll('figcaption').length}));
      const tabGroups=all('[data-tabs]').map((root,index)=>{
        const tabs=Array.from(root.querySelectorAll('[role="tab"]')).map(tab=>{
          const target=tab.getAttribute('aria-controls');
          const panel=target?document.getElementById(target):null;
          return {label:name(tab),controls:target||'',panel_exists:!!panel,panel_visible:!!(panel&&!panel.hidden&&getComputedStyle(panel).display!=='none'&&getComputedStyle(panel).visibility!=='hidden'),selected:tab.getAttribute('aria-selected')==='true'};
        });
        return {id:root.id||'',index,tabs};
      });

      const dataAttributeElements=all('*').map(e=>{
        const attributes=Array.from(e.attributes).filter(a=>a.name.toLowerCase().startsWith('data-')).map(a=>a.name.toLowerCase()).sort();
        if(!attributes.length)return null;
        const contexts=[];
        if(e.matches('[data-open]'))contexts.push('modal-trigger');
        if(e.closest('[data-tabs]'))contexts.push('tabs');
        if(e.closest('[class*="__gallery"]'))contexts.push('gallery');
        if(e.closest('details'))contexts.push('details');
        if(e.matches('[role="tab"],[role="menuitem"],[aria-expanded]'))contexts.push('accessible-control');
        return {id:e.id||'',tag:e.tagName.toLowerCase(),classes:typeof e.className==='string'?e.className.split(/\s+/).filter(Boolean).slice(0,8):[],attributes,contexts};
      }).filter(Boolean).slice(0,500);

      const fragments=links.filter(x=>{try{const u=new URL(x.href);return u.origin===location.origin&&u.pathname===location.pathname&&u.hash;}catch(_){return false;}}).map(x=>({href:x.href,exists:!!document.getElementById(decodeURIComponent(new URL(x.href).hash.slice(1)))}));
      return {url:location.href,title:document.title,links,controls,forms,details,modal_triggers:modalTriggers,dialogs,galleries,tab_groups:tabGroups,data_attribute_elements:dataAttributeElements,fragments,
        focusableCount:all('a[href],button,input,select,textarea,[tabindex]:not([tabindex="-1"])').filter(visible).length,
        positiveTabindexElements:all('[tabindex]').filter(e=>visible(e)&&e.tabIndex>0).slice(0,100).map((e,index)=>({id:e.id||'',tag:e.tagName.toLowerCase(),tabIndex:e.tabIndex,name:name(e),documentIndex:Array.prototype.indexOf.call(document.querySelectorAll('*'),e)}))};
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
                    focus.append(page.evaluate("() => {const e=document.activeElement;return e?{tag:e.tagName.toLowerCase(),id:e.id||'',name:e.getAttribute('name')||'',type:e.type||'',formId:e.form?.id||'',formIndex:e.form?Array.prototype.indexOf.call(document.forms,e.form):-1,documentIndex:Array.prototype.indexOf.call(document.querySelectorAll('*'),e),role:e.getAttribute('role')||'',tabIndex:e.tabIndex,text:(e.innerText||e.getAttribute('aria-label')||'').trim().slice(0,100),haspopup:e.getAttribute('aria-haspopup')||'',expanded:e.getAttribute('aria-expanded')||'',controls:e.getAttribute('aria-controls')||'',visible:!!(e.getBoundingClientRect().width&&e.getBoundingClientRect().height)}:null}"))
            except Exception as exc:
                nav_error=str(exc)[:1200]; inventory={}; probes=[]; focus=[]
            snapshots.append({"inventory":inventory,"reversible_probes":probes,"keyboard_focus_sequence":focus,
                "console_errors":console[:100],"page_errors":errors[:100],"failed_requests":failed[:100],"navigation_error":nav_error})
        finally: browser.close()
    snap=snapshots[0]; inv=snap["inventory"]
    issues=collect_interaction_issues(inv,snap["reversible_probes"],snap["page_errors"],snap.get("navigation_error"),snap["keyboard_focus_sequence"])
    dependency_graph = summarize_interaction_dependencies(inv)
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"target":value,
      "status":"interaction_observation_requires_human_review","inventory":inv,"dependency_graph":dependency_graph,"reversible_probes":snap["reversible_probes"],
      "keyboard_focus_sequence":snap["keyboard_focus_sequence"],"console_errors":snap["console_errors"],
      "page_errors":snap["page_errors"],"failed_requests":snap["failed_requests"],"issues":issues,
      "summary":{"links":len(inv.get("links",[])),"controls":len(inv.get("controls",[])),"forms":len(inv.get("forms",[])),"modal_triggers":len(inv.get("modal_triggers",[])),"dialogs":len(inv.get("dialogs",[])),"galleries":len(inv.get("galleries",[])),"data_attribute_elements":len(inv.get("data_attribute_elements",[])),"tab_groups":len(inv.get("tab_groups",[])),
        "focusable_count":inv.get("focusableCount",0),"keyboard_steps_observed":len(snap["keyboard_focus_sequence"]),"positive_tabindex_elements":len(inv.get("positiveTabindexElements",[])),
        "errors":sum(x["severity"]=="error" for x in issues),"warnings":sum(x["severity"]=="warning" for x in issues)},
      "safety":{"forms_submitted":False,"native_tab_buttons_clicked":True,"arbitrary_buttons_clicked":False,"links_clicked":False,"external_links_opened":False,"details_state_restored":True,"tab_state_restored":True,"keyboard_actions":"Tab-only traversal; no activation keys sent"},
      "limitations":["This is a conservative smoke observation, not an end-to-end test suite.","Only native button[role=tab] controls inside data-tabs roots are clicked and restored; arbitrary buttons, links and forms are never activated or submitted.","Custom modal triggers are inventoried but not activated because they may start video or other side effects. Native dialog open/close is reversible. Gallery markup is inventoried without image activation. Keyboard focus order is sampled, not judged for correctness.","Contrast, computed accessible names, screen-reader output, async business logic and all responsive states require dedicated testing."],
      "approval":{"interaction_reviewed":False,"keyboard_accessibility_approved":False,"forms_approved":False,"release_authorized":False}}
    stem=Path(page_name or urlparse(value).path or "page").stem or "page"
    jp=out/f"{stem}.interaction-audit.json"; mp=out/f"{stem}.interaction-audit.md"
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Interaction audit: {page_name or value}","",
      "## Interaction dependency graph",
      f"- Graph nodes: {len(dependency_graph['nodes'])}",
      f"- Declared relationships: {len(dependency_graph['edges'])}",
      f"- Shared targets: {len(dependency_graph['shared_targets'])}"]
    for edge in dependency_graph["edges"][:100]:
        lines.append(f"- {edge['from']} --{edge['relation']}--> {edge['to']} ({edge['evidence']})")
    for note in dependency_graph["limitations"]:
        lines.append(f"- Limitation: {note}")
    lines += ["",f"- Links: {result['summary']['links']}",f"- Controls: {result['summary']['controls']}",f"- Forms: {result['summary']['forms']}",f"- Keyboard focus steps observed: {result['summary']['keyboard_steps_observed']}",f"- Errors: {result['summary']['errors']}",f"- Warnings: {result['summary']['warnings']}",""]
    for issue in issues: lines.append(f"- **{issue['severity'].upper()} · {issue['code']}** — {issue.get('message') or issue.get('element')}")
    lines += ["","## Safety","- No forms were submitted; no arbitrary buttons or links were activated.","- Native details elements were toggled and immediately restored.","- Only native button tabs inside data-tabs roots were clicked; the original tab selection was restored.","- Native dialogs were opened and closed where initially closed; custom data-open triggers were inventoried but never activated.","- Gallery images, alt text and captions were inventoried without clicking image links.","","Human review is required; this report does not grant release approval."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    result["json_path"]=str(jp); result["markdown_path"]=str(mp)
    return result
