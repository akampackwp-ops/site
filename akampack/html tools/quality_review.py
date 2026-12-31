"""Heuristic editorial QA for writer-returned JSON; never auto-approves copy."""
from __future__ import annotations
import json, re
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

GENERIC_PHRASES = (
 "با بهترین کیفیت","کیفیت بی‌نظیر","پیشرو در صنعت","متناسب با نیاز شما",
 "راهکارهای نوین","رضایت مشتریان","کیفیت برتر","بهترین انتخاب",
 "best quality","industry-leading","innovative solutions","customer satisfaction",
 "tailored to your needs","the best choice"
)

def _load(path):
    try: return json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError): return None

def _tokens(value):
    return set(re.findall(r"[\w\u0600-\u06ff]+", str(value or "").casefold()))

def _similarity(a,b):
    aa,bb=_tokens(a),_tokens(b)
    return len(aa&bb)/max(1,len(aa|bb))

def _normalize_digits(value):
    return str(value or "").translate(str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", "01234567890123456789"))

def _numeric_values(value):
    normalized = _normalize_digits(value).replace(",", ".")
    return set(re.findall(r"(?<![\w])\d+(?:\.\d+)?", normalized))

def _factual_markers(value):
    normalized = _normalize_digits(value).casefold()
    patterns = (
        r"\b(?:ldpe|lldpe|hdpe|mdpe|pe|pp|pet)\b",
        r"\b\d+(?:[.,]\d+)?\s*(?:%|percent|micron|microns|µm|mm|cm|m|kg|g|ton|tons|تن|کیلوگرم|گرم|میکرون|میلی\s*متر|سال|ماه|روز)\b",
        r"\b(?:iso\s*\d+|astm\s*[a-z]?\s*\d+|en\s*\d+|ce|fda)\b",
        r"\b\d+(?:[.,]\d+)?\s*(?:درصد|٪)\b",
    )
    found = []
    for pattern in patterns:
        found.extend(re.findall(pattern, normalized, flags=re.IGNORECASE))
    return set(found)

def _text(section):
    return " ".join(str(section.get(k) or "") for k in ("heading","body","supporting_detail","cta_label")).strip()

def review_copy(output_dir,page_name,draft_path=None):
    out=Path(output_dir); stem=Path(page_name).stem
    packet_path=out/"pages"/(stem+".writing-packet.json")
    packet=_load(packet_path)
    if not packet: raise SystemExit(f"Writing packet missing: {packet_path}. Run writing-packet first.")
    source_map={}
    for sec in packet.get("sections",[]):
        for ev in sec.get("evidence",[]):
            source_id = ev.get("source_id")
            if source_id:
                source_map[source_id] = {
                    "path": ev.get("path"),
                    "excerpt": ev.get("verbatim_excerpt") or "",
                }
    source=draft_path or out/"pages"/(stem+".draft.json")
    draft=_load(source)
    if not isinstance(draft,dict) or not isinstance(draft.get("sections"),list):
        raise SystemExit(f"Draft JSON missing or invalid: {source}. Expected an object with a sections array.")
    findings=[]; metrics=[]; seen_sections=set()
    def add(code,severity,section,message,detail=None):
        findings.append({"code":code,"severity":severity,"section_id":section,"message":message,"detail":detail})
    for section in draft["sections"]:
        if not isinstance(section,dict): continue
        sid=str(section.get("section_id") or "")
        if sid in seen_sections: add("duplicate_section_id","error",sid,"Section ID appears more than once.")
        seen_sections.add(sid)
        text=_text(section); chars=len(text); words=len(_tokens(text))
        metrics.append({"section_id":sid,"characters":chars,"unique_tokens":words})
        if not text: add("empty_section","warning",sid,"No copy supplied for this section.")
        for phrase in GENERIC_PHRASES:
            if phrase.casefold() in text.casefold():
                add("generic_phrase","warning",sid,"Potentially generic marketing phrase; replace with a specific, evidenced message.",phrase)
        claims=section.get("claim_ledger",[])
        if not isinstance(claims,list): claims=[]
        claim_texts={str(x.get("claim_text","")).strip() for x in claims if isinstance(x,dict)}
        ledger_numbers = set()
        for claim in claims:
            if not isinstance(claim,dict): continue
            claim_text=str(claim.get("claim_text") or "").strip()
            ids=claim.get("source_ids") if isinstance(claim.get("source_ids"),list) else []
            paths=claim.get("source_paths") if isinstance(claim.get("source_paths"),list) else []
            if not claim_text: add("empty_claim_record","error",sid,"Claim ledger entry has no exact claim text.")
            elif claim_text not in text:
                add("claim_not_found_in_copy","error",sid,"Claim ledger text is not an exact substring of the returned copy.",claim_text)
            if not ids:
                add("claim_without_source","error",sid,"A factual claim has no source ID.",claim_text)
            valid_sources=[]
            for source_id in ids:
                if source_id not in source_map:
                    add("unknown_source_id","error",sid,"Claim references a source ID absent from the writing packet.",source_id)
                else:
                    source_record=source_map[source_id]
                    if source_record["path"] not in paths:
                        add("source_path_mismatch","error",sid,"Claim ledger path does not match the packet's source mapping.",{"source_id":source_id,"expected_path":source_record["path"],"provided_paths":paths})
                    valid_sources.append(source_record)
            claim_numbers = _numeric_values(claim_text)
            ledger_numbers.update(claim_numbers)
            cited_numbers = set().union(*(_numeric_values(item["excerpt"]) for item in valid_sources)) if valid_sources else set()
            if claim_numbers and valid_sources and not claim_numbers.issubset(cited_numbers):
                add("claim_value_not_in_source_excerpt","error",sid,"Claim contains numeric values absent from all cited source excerpts.",{"claim_values":sorted(claim_numbers),"cited_values":sorted(cited_numbers),"source_ids":ids})
            if claim_numbers and claim.get("qualifiers_preserved") is not True:
                add("claim_qualifiers_not_confirmed","error",sid,"Numeric claims require explicit human confirmation that conditions, ranges and qualifiers were preserved.",claim_text)
            if _factual_markers(claim_text) and not valid_sources:
                add("factual_marker_without_valid_source","error",sid,"Product codes, units or standards require a valid packet source.",claim_text)
        unledgered_values = _numeric_values(text) - ledger_numbers
        if unledgered_values:
            add("unledgered_numeric_fact","error",sid,"Numeric values appear in copy but are absent from the claim ledger.",sorted(unledgered_values))
        for marker in _factual_markers(text):
            if not any(marker in claim.casefold() for claim in claim_texts):
                add("unledgered_product_or_standard_marker","error",sid,"A product code, unit or standard appears outside the claim ledger.",marker)
        for key in ("heading","body","supporting_detail","cta_label"):
            value=str(section.get(key) or "").strip()
            if value and len(_tokens(value))>4 and value not in claim_texts and section.get(key+"_contains_factual_claims") is True:
                add("unledgered_factual_copy","error",sid,"Field is marked factual but has no exact matching claim-ledger entry.",key)
        budget=section.get("length_budget")
        if isinstance(budget,dict):
            for field,metric in (("max_characters",chars),("max_words",words)):
                limit=budget.get(field)
                if isinstance(limit,int) and limit>=0 and metric>limit:
                    add("length_budget_exceeded","warning",sid,f"Text exceeds declared {field}.",{"actual":metric,"limit":limit})
    texts=[(str(s.get("section_id") or ""),_text(s)) for s in draft["sections"] if isinstance(s,dict) and _text(s)]
    for i,(sid,a) in enumerate(texts):
        for other,b in texts[i+1:]:
            score=_similarity(a,b)
            if score>=0.72:
                add("possible_repetition","warning",sid,"Two sections have high lexical overlap; human editor should assess semantic duplication.",{"other_section":other,"jaccard":round(score,3)})
    expected={str(x.get("section_id")) for x in packet.get("sections",[])}
    for missing in sorted(expected-seen_sections):
        add("missing_expected_section","warning",missing,"Expected section is absent from the returned draft.")
    for extra in sorted(seen_sections-expected):
        add("unexpected_section","warning",extra,"Draft contains a section not present in the writing packet.")
    counts=Counter(x["severity"] for x in findings)
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"status":"heuristic_review_requires_human_editor","input_draft":str(source),"page":page_name,"metrics":metrics,"summary":{"errors":counts["error"],"warnings":counts["warning"],"sections_received":len(seen_sections),"sections_expected":len(expected)},"findings":findings,"limitations":["Lexical overlap is not semantic duplicate detection; review warnings in context.","Numeric values are compared with cited excerpts, but semantic support and qualifier equivalence still require a human to open the source document.",
        "Factual-marker detection is heuristic and cannot identify every factual sentence; the writer must ledger every factual claim, not only detected numbers or product codes.","Absence of a warning is not proof that copy is accurate, persuasive, legally safe or on-brand.","Visual fit is checked only when a designer supplies an explicit length_budget in the draft; no CSS layout measurement is performed.","This report never approves copy or authorizes HTML generation."],"approval":{"human_editor_reviewed":False,"all_claims_verified":False,"repetition_reviewed":False,"visual_fit_confirmed":False,"copy_approved":False,"html_generation_authorized":False}}
    jp=out/"pages"/(stem+".quality-review.json"); mp=out/"pages"/(stem+".quality-review.md")
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Editorial quality review: {page_name}","","- Status: heuristic review; human approval required",f"- Errors: {counts['error']}",f"- Warnings: {counts['warning']}","", "## Findings"]
    if findings:
        for item in findings: lines.append(f"- **{item['severity'].upper()} · {item['code']} · {item['section_id']}** — {item['message']}"+(f" ({item['detail']})" if item.get("detail") is not None else ""))
    else: lines.append("- No heuristic findings. This is not a quality approval.")
    lines += ["","## Section metrics"]+[f"- {m['section_id']}: {m['characters']} characters; {m['unique_tokens']} unique tokens" for m in metrics]
    lines += ["","## Limitations"]+["- "+x for x in result["limitations"]]
    lines += ["","Copy approval and HTML generation remain disabled."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    return {"json":str(jp),"markdown":str(mp),"review":result}
