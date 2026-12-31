"""Compare two Chromium audit reports for measurable regressions; screenshot judgement remains human."""
from __future__ import annotations
import json
from datetime import datetime,timezone
from pathlib import Path

def _read(path):
 try:
  data=json.loads(Path(path).read_text(encoding="utf-8-sig"))
 except (OSError,json.JSONDecodeError) as exc:
  raise SystemExit(f"Cannot read browser audit JSON {path}: {exc}") from exc
 if not isinstance(data,dict) or not isinstance(data.get("snapshots"),list):
  raise SystemExit(f"Invalid browser audit report: {path}")
 return data

def _metrics(shot):
 snap=shot.get("snapshot",{})
 return {
  "horizontal_overflow": bool(snap.get("horizontalOverflow")),
  "broken_images": len(snap.get("brokenImages",[])),
  "page_errors": len(shot.get("page_errors",[])),
  "console_errors": len(shot.get("console_errors",[])),
  "failed_requests": len(shot.get("failed_requests",[])),
  "direction_mismatches": snap.get("directionDiagnostics",{}).get("directionMismatches"),
  "mixed_script_samples": snap.get("directionDiagnostics",{}).get("mixedScriptSamples"),
  "font_status": snap.get("fonts",{}).get("status"),
  "font_checks_failed": sum(x.get("regular") is False for x in snap.get("fonts",{}).get("checks",[])),
  "clipped_overflow_candidates": len(snap.get("clippedOverflowCandidates",[])),
  "images": len(snap.get("images",[])),
  "screenshot": shot.get("screenshot"),
  "navigation_error": bool(shot.get("navigation_error"))
 }

def compare_browser_audits(before_path,after_path,output_dir=None,page_name=None):
 before,after=_read(before_path),_read(after_path)
 bmap={x.get("name"):x for x in before["snapshots"]}
 amap={x.get("name"):x for x in after["snapshots"]}
 names=list(dict.fromkeys(list(bmap)+list(amap)))
 rows=[]
 lower_better=("broken_images","page_errors","console_errors","failed_requests","direction_mismatches","font_checks_failed","clipped_overflow_candidates")
 for name in names:
  if name not in bmap or name not in amap:
   rows.append({"viewport":name,"status":"not_comparable","before":_metrics(bmap[name]) if name in bmap else None,"after":_metrics(amap[name]) if name in amap else None})
   continue
  old,new=_metrics(bmap[name]),_metrics(amap[name])
  changes=[]
  for key in lower_better:
   if old[key] is not None and new[key] is not None and new[key]!=old[key]:
    changes.append({"metric":key,"before":old[key],"after":new[key],"result":"improved" if new[key]<old[key] else "regressed"})
  if old["horizontal_overflow"]!=new["horizontal_overflow"]:
   changes.append({"metric":"horizontal_overflow","before":old["horizontal_overflow"],"after":new["horizontal_overflow"],"result":"improved" if old["horizontal_overflow"] else "regressed"})
  if old["font_status"]!=new["font_status"]:
   changes.append({"metric":"font_status","before":old["font_status"],"after":new["font_status"],"result":"changed_review"})
  if old["navigation_error"]!=new["navigation_error"]:
   changes.append({"metric":"navigation_error","before":old["navigation_error"],"after":new["navigation_error"],"result":"improved" if old["navigation_error"] else "regressed"})
  outcomes={x["result"] for x in changes}
  status="regression_detected" if "regressed" in outcomes else "measurable_improvement" if "improved" in outcomes else "changed_needs_review" if changes else "no_measurable_change"
  rows.append({"viewport":name,"status":status,"before":old,"after":new,"changes":changes})
 regression=sum(x["status"]=="regression_detected" for x in rows)
 improvements=sum(x["status"]=="measurable_improvement" for x in rows)
 result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"page":page_name or after.get("page") or after.get("target"),
  "before_report":str(Path(before_path)),"after_report":str(Path(after_path)),
  "summary":{"viewports_compared":sum(x["status"]!="not_comparable" for x in rows),"regression_viewports":regression,"improved_viewports":improvements,
   "status":"regressions_detected" if regression else "improvement_observed" if improvements else "no_measurable_improvement"},
  "viewports":rows,"approval":{"regression_free":False,"visual_review_complete":False,"production_ready":False},
  "limitations":["This comparison uses DOM/browser diagnostics, not pixel-diff or semantic visual understanding.","Font checks can be inconclusive when browser fallback fonts are used or CSS font-face names are aliased.","Counts can change because page content changed; review context before treating every difference as a regression.","A result without measured regressions is not proof of visual equivalence or production readiness."]}
 if output_dir:
  out=Path(output_dir); out.mkdir(parents=True,exist_ok=True); stem=Path(result["page"] or "page").stem
  jp=out/(stem+".browser-regression.json"); mp=out/(stem+".browser-regression.md")
  jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\\n",encoding="utf-8")
  lines=["# Browser regression comparison — "+str(result["page"]),"",f"- Status: {result['summary']['status']}",f"- Viewports compared: {result['summary']['viewports_compared']}",""]
  for row in rows:
   lines += ["## "+row["viewport"]+" — "+row["status"]]
   for change in row.get("changes",[]): lines.append(f"- {change['metric']}: {change['before']} → {change['after']} ({change['result']})")
  lines += ["","## Required review"]+["- "+x for x in result["limitations"]]+["","Open before/after screenshots at the same viewport and visually inspect typography, layout, image crop, spacing, and interactions."]
  mp.write_text("\\n".join(lines)+"\\n",encoding="utf-8")
  result["json_path"]=str(jp); result["markdown_path"]=str(mp)
 return result
