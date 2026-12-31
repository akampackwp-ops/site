"""Build a source-traceable content blueprint; do not fabricate or auto-write copy."""
from __future__ import annotations
import json, re
from datetime import datetime, timezone
from pathlib import Path

ALIASES = {
 "hero":["معرفی","ارزش پیشنهادی","مزیت","شرکت","خدمات","محصول","راهکار","intro","overview","value proposition"],
 "proof":["گواهی","استاندارد","مجوز","تأییدیه","کیفیت","تضمین","certification","standard","quality","proof"],
 "offer":["محصول","خدمات","راهکار","قابلیت","مشخصات","product","service","solution","specification"],
 "process":["فرآیند","مراحل","روش","تولید","سفارش","process","manufacturing","workflow"],
 "evidence":["پروژه","نمونه","کاربرد","مشتری","تصویر","case","application","portfolio"],
 "faq":["پرسش","سوال","شرایط","ارسال","پرداخت","سوالات متداول","faq","shipping","payment"],
 "conversion":["تماس","مشاوره","درخواست","ارتباط","آدرس","تلفن","contact","quote","request"],
}

def _load(path, default):
    try: return json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError): return default

def _tokens(text):
    return {x for x in re.findall(r"[\w\u0600-\u06ff]+", str(text or "").casefold()) if len(x)>2}

def _paragraphs(text):
    blocks=re.split(r"\n\s*\n", text or "")
    return [re.sub(r"\s+"," ",b).strip() for b in blocks if len(re.sub(r"\s+"," ",b).strip())>=35]

def _rank_sources(documents, query_terms, aliases, limit=5):
    results=[]
    for doc in documents:
        if not isinstance(doc,dict) or not isinstance(doc.get("text"),str): continue
        for index, paragraph in enumerate(_paragraphs(doc["text"])):
            overlap=sorted(_tokens(paragraph).intersection(query_terms | aliases))
            if overlap:
                score=len(overlap)/max(1,len(query_terms | aliases))
                results.append((score,len(overlap),doc.get("path",""),index,paragraph,overlap))
    results.sort(key=lambda x:(-x[0],-x[1],x[2],x[3]))
    chosen=[]; seen=set()
    for score,count,path,index,paragraph,overlap in results:
        key=(path,paragraph)
        if key in seen: continue
        seen.add(key)
        chosen.append({"source_path":"docs-brand/"+path,"excerpt":paragraph[:900],"matched_terms":overlap,
                       "relevance_score":round(score,4),"evidence_type":"verbatim_source_excerpt_requires_human_interpretation"})
        if len(chosen)>=limit: break
    return chosen

def _candidate_fit(candidate, page_terms, section_terms, aliases):
    """Conservative relevance check; keyword overlap is navigation, never proof."""
    statement_terms = _tokens(candidate.get("text", ""))
    heading_terms = _tokens(" ".join(candidate.get("subject_context", [])))
    requested = section_terms | aliases
    statement_hits = sorted(statement_terms & requested)
    heading_hits = sorted(heading_terms & requested)
    page_hits = sorted((statement_terms | heading_terms) & page_terms)
    category = candidate.get("category", "general_statement")
    product_specific = category == "product_specification"
    # Product claims need more than a generic shared word: at least two
    # section-specific statement matches and one page-subject match.
    if product_specific:
        eligible = len(statement_hits) >= 2 and bool(page_hits)
    else:
        eligible = bool(statement_hits) or len(heading_hits) >= 2
    if not eligible:
        return None
    return {
        "relationship_status": "strong_context_match" if len(statement_hits) >= 2 and page_hits else "contextual_match_requires_human_check",
        "statement_match_terms": statement_hits,
        "heading_match_terms": heading_hits,
        "page_subject_match_terms": page_hits,
        "product_specific": product_specific,
        "approval_usable": candidate.get("approval") is True and len(statement_hits) >= 2 and bool(page_hits),
        "policy": "Relevance is a navigation aid only; human review must confirm product, application, conditions and source meaning.",
    }


def build_content_blueprint(output_dir,page_name):
    out=Path(output_dir); stem=Path(page_name).stem
    brief_path=out/"pages"/(stem+".design-brief.json")
    architecture_path=out/"pages"/(stem+".page-architecture.json")
    brief,architecture=_load(brief_path,{}),_load(architecture_path,{})
    if not brief: raise SystemExit(f"Design brief not found: {brief_path}. Run design-brief first.")
    if not architecture: raise SystemExit(f"Page architecture not found: {architecture_path}. Run page-architecture first.")
    docs=_load(out/"brand-docs-index.json",[])
    if not isinstance(docs,list): docs=[]
    knowledge=_load(out/"brand-knowledge.json",{})
    if not isinstance(knowledge,dict): knowledge={}
    knowledge_candidates=knowledge.get("candidates",[]) if isinstance(knowledge.get("candidates",[]),list) else []
    knowledge_conflicts=knowledge.get("conflicts",[]) if isinstance(knowledge.get("conflicts",[]),list) else []
    page=architecture.get("page",{})
    page_terms=_tokens(" ".join(str(page.get(k,"")) for k in ("goal","audience","primary_action")))
    sections=[]
    for section in architecture.get("section_map",[]):
        sid=section.get("id",""); aliases=_tokens(" ".join(ALIASES.get(sid,[])))
        query_terms=page_terms | _tokens(section.get("purpose","")) | _tokens(" ".join(section.get("content_inputs",[])))
        excerpts=_rank_sources(docs,query_terms,aliases)
        section_query=_tokens(section.get("purpose","")+" "+" ".join(section.get("content_inputs",[])))
        relevant_candidates=[]
        for candidate in knowledge_candidates:
            if not isinstance(candidate,dict): continue
            fit = _candidate_fit(candidate, page_terms, section_query, aliases)
            if fit:
                relevant_candidates.append({
                    "candidate_id":candidate.get("candidate_id"),
                    "category":candidate.get("category"),
                    "text":candidate.get("text"),
                    "source":candidate.get("source",{}),
                    "subject_context":candidate.get("subject_context",[]),
                    "scope_signals":candidate.get("scope_signals",[]),
                    "review_status":candidate.get("review_status","unverified_candidate"),
                    **fit,
                    "approval":fit["approval_usable"]
                })
        candidate_ids={item.get("candidate_id") for item in relevant_candidates}
        relevant_conflicts=[{
            "conflict_id":conflict.get("conflict_id"),
            "candidate_ids":conflict.get("candidate_ids",[]),
            "source_paths":conflict.get("source_paths",[]),
            "status":conflict.get("status"),
            "resolution":conflict.get("resolution"),
            "blocking":conflict.get("blocking", True)
        } for conflict in knowledge_conflicts if candidate_ids.intersection(set(conflict.get("candidate_ids",[])))]
        sections.append({
          "section_id":sid,"role":section.get("role"),"purpose":section.get("purpose"),"priority":section.get("priority"),
          "source_evidence":excerpts,
          "knowledge_candidates":relevant_candidates,
          "knowledge_conflicts":relevant_conflicts,
          "claim_assignment_policy":"Candidates appear only when source wording and page/section terms pass conservative relevance checks. Product specifications require multiple section-specific matches and a page-subject match. This is not proof of applicability; human verification remains mandatory.",
          "evidence_status":"conflicts_require_human_resolution" if any(item.get("blocking") for item in relevant_conflicts) else ("source_excerpts_available_for_review" if excerpts or relevant_candidates else "no_relevant_source_excerpt_found"),
          "copywriting_instructions":[
            "Write for the stated audience and this section's single purpose.",
            "Use only claims supported by cited source documents; preserve exact units, qualifiers and conditions.",
            "Do not turn an excerpt into a stronger promise than the source makes.",
            "Prefer concrete, differentiated information over generic marketing phrases.",
            "If sources do not answer a necessary question, record a content gap and ask for evidence.",
            "Review the brand-knowledge candidate ledger; candidates are unverified, and any related unresolved conflict blocks use of that claim until a human resolves it.",
            "Do not repeat the same claim or benefit in multiple sections; assign it one primary location."],
          "draft_slots":[{"purpose":"heading","text":"","source_paths":[]},{"purpose":"supporting_copy","text":"","source_paths":[]},{"purpose":"proof_or_detail","text":"","source_paths":[]}],
          "human_review_required":True})
    blueprint={
      "schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),
      "page":page,"status":"evidence_pack_not_final_copy",
      "source_policy":{"only_authoritative_brand_source":"docs-brand","excerpt_policy":"Verbatim paragraph excerpts are search aids, not approved claims or finished copy.","no_source_no_claim":True,"no_automatic_fact_extraction":False,"candidate_extraction_is_heuristic":True,"brand_knowledge_review_status":knowledge.get("status","not_generated"),"conflicts_block_claim_use":True},
      "sections":sections,
      "global_editorial_rules":[
        "Every factual statement, proper company name, number, product specification, certification and guarantee must link to a docs-brand source path.",
        "Do not infer facts from photos, filenames, visual reviews, design references, or base-site assets.",
        "Do not invent customer testimonials, awards, capacities, market leadership, delivery promises, or comparative claims.",
        "Avoid filler, repeated slogans, generic superlatives and keyword stuffing.",
        "Use the audience's vocabulary where supported by source material; explain technical terms when needed.",
        "Keep one primary message per section and vary sentence structure and rhythm across the page.",
        "Respect the selected architecture's sequence and each section's visual space; concise copy is preferable to shrinking or distorting the layout.",
        "Unanswered facts remain explicit questions; do not silently fill gaps."],
      "quality_checks":{"all_claims_have_source_paths":False,"no_duplicate_primary_claims":False,"audience_and_intent_match":False,"section_purpose_is_clear":False,"text_length_fits_design":False,"human_editorial_approval":False},
      "readiness":{"copy_approved":False,"html_generation_authorized":False,"reason":"This evidence pack contains excerpts and empty draft slots; it is not finished copy and grants no HTML-generation permission."}}
    jp=out/"pages"/(stem+".content-blueprint.json"); mp=out/"pages"/(stem+".content-blueprint.md")
    jp.write_text(json.dumps(blueprint,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Content evidence blueprint: {page_name}","",f"- Goal: {page.get('goal') or '[not defined]'}",f"- Audience: {page.get('audience') or '[not defined]'}",f"- Primary action: {page.get('primary_action') or '[not defined]'}","","> Source excerpts are verbatim research aids. They are not approved claims or finished marketing copy."]
    for section in sections:
        lines += ["",f"## {section['section_id']} — {section['role']}",section["purpose"],f"Evidence status: {section['evidence_status']}"]
        if section["source_evidence"]:
            for item in section["source_evidence"]:
                lines += [f"- Source: {item['source_path']}",f"  - Matched terms: {', '.join(item['matched_terms'])}",f"  - Excerpt: {item['excerpt']}"]
        else: lines.append("- No matching source paragraph. Treat factual copy as a content gap.")
        if section["knowledge_candidates"]:
            lines += ["","Knowledge candidates (UNVERIFIED):"] + [f"- {item['candidate_id']}: {item['text']} — {item['source'].get('path','')}" for item in section["knowledge_candidates"]]
        if section["knowledge_conflicts"]:
            lines += ["","BLOCKING CONFLICTS — do not use these claims until human resolution:"] + [f"- {item['conflict_id']}: {', '.join(item['source_paths'])}" for item in section["knowledge_conflicts"]]
        lines += ["","Draft slots (fill only after interpreting sources):","- Heading: [draft + source paths]","- Supporting copy: [draft + source paths]","- Proof/detail: [draft + source paths]"]
    lines += ["","## Editorial safeguards"]+["- "+x for x in blueprint["global_editorial_rules"]]
    lines += ["","HTML generation remains disabled until every factual claim is sourced and copy is reviewed."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    return {"json":str(jp),"markdown":str(mp),"blueprint":blueprint}
