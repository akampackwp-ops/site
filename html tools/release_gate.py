"""Conservative release-readiness aggregator; never deploys or self-approves a page."""
from __future__ import annotations
import json
from datetime import datetime, timezone
from pathlib import Path

REQUIRED_APPROVALS=("content_reviewed","visual_reviewed","accessibility_reviewed","seo_reviewed","security_reviewed","cms_integration_reviewed")
REPORTS=("validation","accessibility","browser","scenario")

def _read(path):
    try:
        with Path(path).open("r",encoding="utf-8-sig") as stream: return json.load(stream)
    except (OSError,json.JSONDecodeError) as exc:
        return None

def evaluate_release(page_name, report_paths, approvals_path, output_dir):
    stem=Path(page_name).stem
    approvals=_read(approvals_path) if approvals_path else None
    findings=[]; loaded={}
    for kind in REPORTS:
        path=report_paths.get(kind)
        data=_read(path) if path else None
        if data is None:
            findings.append({"severity":"blocker","code":"required_report_missing","report":kind,"path":str(path) if path else None})
            continue
        loaded[kind]=data
    validation=loaded.get("validation",{})
    for kind,data in loaded.items():
        report_page=data.get("page")
        if report_page and Path(str(report_page)).stem!=stem:
            findings.append({"severity":"blocker","code":"report_page_mismatch","report":kind,"expected":stem,"actual":report_page})
    for item in validation.get("findings",[]):
        if item.get("severity")=="error":
            findings.append({"severity":"blocker","code":"html_validation_error","detail":item})
        elif item.get("severity")=="warning":
            findings.append({"severity":"warning","code":"html_validation_warning","detail":item})
    access=loaded.get("accessibility",{})
    for item in access.get("issues",[]):
        sev=item.get("severity")
        if sev=="error": findings.append({"severity":"blocker","code":"accessibility_static_error","detail":item})
        elif sev=="warning": findings.append({"severity":"warning","code":"accessibility_static_warning","detail":item})
    browser=loaded.get("browser",{})
    summary=browser.get("summary",{})
    for viewport in summary.get("horizontal_overflow_viewports",[]):
        findings.append({"severity":"blocker","code":"browser_horizontal_overflow","viewport":viewport})
    for item in summary.get("broken_images",[]):
        findings.append({"severity":"blocker","code":"browser_broken_image","detail":item})
    if summary.get("page_errors",0):
        findings.append({"severity":"blocker","code":"browser_javascript_errors","count":summary["page_errors"]})
    if summary.get("failed_requests",0):
        findings.append({"severity":"warning","code":"browser_failed_requests","count":summary["failed_requests"]})
    if summary.get("font_checks_failed"):
        for viewport,count in summary["font_checks_failed"].items():
            if count: findings.append({"severity":"warning","code":"browser_font_checks_failed","viewport":viewport,"count":count})
    if summary.get("direction_mismatches"):
        for viewport,details in summary["direction_mismatches"].items():
            if details: findings.append({"severity":"warning","code":"browser_direction_mismatch","viewport":viewport,"detail":details})
    snapshots=browser.get("snapshots",[])
    if not snapshots:
        findings.append({"severity":"blocker","code":"browser_snapshots_missing"})
    for shot in snapshots:
        if shot.get("navigation_error"):
            findings.append({"severity":"blocker","code":"browser_navigation_failed","viewport":shot.get("name"),"message":shot["navigation_error"]})
        if not shot.get("screenshot"):
            findings.append({"severity":"warning","code":"browser_screenshot_missing","viewport":shot.get("name")})
        fonts=shot.get("snapshot",{}).get("fonts",{})
        if fonts.get("status") not in {"loaded","loaded_and_ready","unknown"}:
            findings.append({"severity":"warning","code":"browser_font_status","viewport":shot.get("name"),"status":fonts.get("status")})
        for image in shot.get("snapshot",{}).get("brokenImages",[]):
            if not any(x.get("code")=="browser_broken_image" and x.get("detail")==image for x in findings):
                findings.append({"severity":"blocker","code":"browser_broken_image","detail":image,"viewport":shot.get("name")})
    scenario=loaded.get("scenario",{})
    if scenario.get("status")!="passed" or scenario.get("summary",{}).get("failed_viewports",0):
        findings.append({"severity":"blocker","code":"scenario_matrix_not_passed","status":scenario.get("status"),"summary":scenario.get("summary")})
    if scenario.get("approval",{}).get("release_authorized") is True:
        findings.append({"severity":"warning","code":"scenario_cannot_authorize_release","message":"Scenario report approval is ignored; only the separate human approval record is considered."})
    if approvals is None:
        findings.append({"severity":"blocker","code":"human_approval_record_missing","path":str(approvals_path) if approvals_path else None})
        approvals={}
    for key in REQUIRED_APPROVALS:
        if approvals.get(key) is not True:
            findings.append({"severity":"blocker","code":"human_approval_missing","approval":key})
    if approvals.get("page") and Path(approvals["page"]).stem!=stem:
        findings.append({"severity":"blocker","code":"approval_page_mismatch","expected":stem,"actual":approvals["page"]})
    blockers=sum(x["severity"]=="blocker" for x in findings)
    warnings=sum(x["severity"]=="warning" for x in findings)
    status="blocked" if blockers else "review_required" if warnings else "eligible_for_final_human_signoff"
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"page":page_name,
      "status":status,"summary":{"reports_loaded":len(loaded),"reports_required":len(REPORTS),
      "blockers":blockers,"warnings":warnings,"human_approvals_required":len(REQUIRED_APPROVALS),
      "human_approvals_present":sum(approvals.get(x) is True for x in REQUIRED_APPROVALS)},
      "reports":{k:{"path":str(report_paths.get(k)),"loaded":k in loaded} for k in REPORTS},
      "findings":findings,"approval":{"all_human_reviews_present":blockers==0 and warnings==0,
      "deployment_performed":False,"production_ready":False,"release_authorized":False},
      "limitations":["This gate aggregates selected report files; it does not rerun audits or inspect the live site.",
      "A report may be stale or refer to another page; review timestamps, target URLs and source revisions manually.",
      "SEO, security and CMS integration approvals are declarations by a human reviewer, not automated certifications.",
      "A clean gate result is eligibility for a final human sign-off only. No files are deployed or published."]}
    out=Path(output_dir); out.mkdir(parents=True,exist_ok=True)
    jp=out/f"{stem}.release-gate.json"; mp=out/f"{stem}.release-gate.md"
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Release readiness gate — {page_name}","",f"- Status: **{status}**",
      f"- Reports loaded: {len(loaded)}/{len(REPORTS)}",f"- Blockers: {blockers}",f"- Warnings: {warnings}",
      f"- Human approvals: {result['summary']['human_approvals_present']}/{len(REQUIRED_APPROVALS)}","",
      "## Findings"]
    lines += [f"- **{x['severity'].upper()} · {x['code']}** — {x.get('approval') or x.get('viewport') or x.get('report') or x.get('message') or x.get('count') or ''}" for x in findings] or ["- No automated blockers or warnings detected."]
    lines += ["","## Required human approvals"]+[f"- [{'x' if approvals.get(x) is True else ' '}] {x}" for x in REQUIRED_APPROVALS]
    lines += ["","## Limitations"]+["- "+x for x in result["limitations"]]+["","No deployment or publication was performed."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    result["json_path"]=str(jp); result["markdown_path"]=str(mp)
    return result
