"""Compile an actionable, source-bounded writing brief for a human/AI copywriter."""
from __future__ import annotations
import json
from datetime import datetime, timezone
from pathlib import Path

def _load(path):
    try: return json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError): return None

def build_writing_packet(output_dir, page_name, language="fa", tone=""):
    out=Path(output_dir); stem=Path(page_name).stem
    blueprint=_load(out/"pages"/(stem+".content-blueprint.json"))
    architecture=_load(out/"pages"/(stem+".page-architecture.json"))
    brief=_load(out/"pages"/(stem+".design-brief.json"))
    knowledge=_load(out/"brand-knowledge.json") or {}
    if not isinstance(knowledge,dict): knowledge={}
    if not blueprint: raise SystemExit("Content blueprint missing. Run content-blueprint first.")
    if not architecture: raise SystemExit("Page architecture missing. Run page-architecture first.")
    if not brief: raise SystemExit("Design brief missing. Run design-brief first.")
    page=architecture.get("page",{})
    sections=[]
    page_source_counter = 0
    for section in blueprint.get("sections",[]):
        evidence=[]
        for item in section.get("source_evidence",[]):
            page_source_counter += 1
            evidence.append({"source_id":f"S{page_source_counter:03d}","path":item.get("source_path"),"verbatim_excerpt":item.get("excerpt"),"review_status":"unverified_excerpt"})
        blocking_ids = {
            candidate_id
            for conflict in section.get("knowledge_conflicts", [])
            if conflict.get("blocking", True)
            for candidate_id in conflict.get("candidate_ids", [])
        }
        knowledge_candidates = []
        for candidate in section.get("knowledge_candidates", []):
            if not isinstance(candidate, dict):
                continue
            candidate_id = candidate.get("candidate_id")
            source = candidate.get("source", {})
            usable = candidate.get("approval") is True and candidate_id not in blocking_ids
            knowledge_candidates.append({
                "candidate_id": candidate_id,
                "text": candidate.get("text"),
                "category": candidate.get("category"),
                "source_path": source.get("path"),
                "source_line": source.get("line"),
                "subject_context": candidate.get("subject_context", []),
                "scope_signals": candidate.get("scope_signals", []),
                "relationship_status": candidate.get("relationship_status", "not_scored"),
                "human_review_status": candidate.get("review_status", "unverified_candidate"),
                "use_status": "human_approved_relevant_candidate_requires_claim_level_citation" if usable else "research_only_do_not_publish_as_fact",
                "approval": usable,
            })
        sections.append({
          "section_id":section.get("section_id"),"role":section.get("role"),"purpose":section.get("purpose"),
          "priority":section.get("priority"),"evidence":evidence,
          "brand_knowledge_candidates":knowledge_candidates,
          "knowledge_conflicts":section.get("knowledge_conflicts", []),
          "writing_task":"Create a differentiated draft for this section using only reviewed evidence.",
          "draft":{"heading":"","body":"","supporting_detail":"","cta_label":""},
          "claim_ledger":[],"open_questions":[],"visual_length_budget":{"status":"not_estimated","instruction":"Designer must provide available line/character budget after selecting layout; do not invent a limit."},
          "review":{"source_accuracy":False,"no_unsupported_claims":False,"no_repetition":False,"audience_fit":False,"length_fit":False}
        })
    packet={
      "schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"status":"writing_instructions_ready_draft_not_written",
      "page":{"filename":page_name,"goal":page.get("goal"),"audience":page.get("audience"),"primary_action":page.get("primary_action"),"language":language,"requested_tone":tone},
      "selected_architecture":architecture.get("selected_option_id") or "not_selected_choose_one_before_drafting",
      "section_sequence":[s.get("id") for s in architecture.get("section_map",[])],
      "sections":sections,
      "brand_knowledge_review":{
        "source_file":"output/brand-knowledge.json",
        "status":knowledge.get("status","not_generated"),
        "unverified_candidate_count":knowledge.get("summary",{}).get("candidate_count",0),
        "potential_conflict_count":knowledge.get("summary",{}).get("conflict_count",0),
        "conflicts":[item for item in knowledge.get("conflicts",[]) if item.get("blocking", True)],
        "rule":"Never use a candidate as an approved fact. Any unresolved conflict blocks the affected claim until documented human resolution."
      },
      "claim_ledger_schema":{"claim_text":"exact factual statement in draft","source_ids":["S01"],"source_paths":["docs-brand/..."],"qualifiers_preserved":False,"review_status":"needs_human_verification"},
      "writer_instructions":[
        "Write original, specific, persuasive copy; do not imitate generic template language or repeat the same benefit across sections.",
        "Use only evidence excerpts marked as reviewed by the human editor. Current excerpts are unverified research aids, not approved facts.",
        "Use brand_knowledge_candidates only as scoped, source-linked fact candidates. A candidate marked human_approved_relevant_candidate_requires_claim_level_citation may be considered, but every sentence still needs its own exact source path and qualifier check.",
        "Never transfer a product specification across product pages based only on a shared keyword, heading, category or similarity score. Confirm the product identity, application and operating conditions in the cited source.",
        "Candidates marked research_only_do_not_publish_as_fact must remain research notes or open questions; do not turn them into factual copy.",
        "Every factual claim, number, unit, company name, product specification, certificate, guarantee, customer reference and comparative statement must have a claim-ledger entry with exact source path.",
        "Never infer facts from images, visual analysis, reference websites, filenames, base-site code or industry convention.",
        "Do not invent metrics, testimonials, awards, certifications, customer names, delivery times, market position or superlatives.",
        "Preserve exact values, units, ranges, conditions, dates and caveats from the source. Do not round or strengthen a claim.",
        "If evidence is missing or contradictory, leave the relevant draft slot empty and add an open question; do not guess.",
        "Check brand_knowledge_review and each section's knowledge_conflicts; unresolved conflicts block the affected claim and must not be silently resolved by choosing one source.",
        "Each section has one communication job. Give each major benefit one primary home; avoid semantic duplication between sections.",
        "Use varied sentence rhythm, concrete verbs and audience-appropriate terminology. Avoid keyword stuffing and empty adjectives.",
        "Do not force copy to fill space. A visual-length budget is unknown until the selected design is measured; report fit issues rather than shrinking type or distorting layout.",
        "Do not produce HTML, CSS or JavaScript in this stage. Return the completed structured JSON packet and a readable Markdown draft.",
        "Do not mark any review flag true unless the corresponding check was actually performed."
      ],
      "required_output":{"format":"JSON plus Markdown","must_include":["all section drafts","claim ledger with source IDs and paths","open questions and content gaps","repetition audit","approximate character counts","unverified claims clearly flagged"],"must_not_include":["HTML/CSS/JS code","unsourced facts","fabricated brand voice facts","assumed visual line budgets"]},
      "approval":{"editorial_review_complete":False,"claims_verified":False,"conflicts_resolved":not any(item.get("blocking", True) for item in knowledge.get("conflicts",[]) if isinstance(item,dict)),"length_fit_confirmed":False,"writing_approved":False,"html_generation_authorized":False}
    }
    jp=out/"pages"/(stem+".writing-packet.json"); mp=out/"pages"/(stem+".writing-packet.md")
    jp.write_text(json.dumps(packet,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Writing packet: {page_name}","","- Status: instructions ready; draft not written",f"- Audience: {page.get('audience') or '[not set]'}",f"- Goal: {page.get('goal') or '[not set]'}",f"- Language: {language}",f"- Tone: {tone or '[derive only from approved brand guidance]'}","","## Non-negotiable rules"]+["- "+x for x in packet["writer_instructions"]]
    for section in sections:
        lines += ["",f"## {section['section_id']} — {section['role']}",section["purpose"],f"Priority: {section['priority']}"]
        if section["evidence"]:
            for e in section["evidence"]:
                lines += [f"- [{e['source_id']}] {e['path']} (UNVERIFIED EXCERPT)",f"  - {e['verbatim_excerpt']}"]
        else: lines.append("- No source excerpt. Leave factual draft empty and list questions.")
        lines += ["","Draft fields: heading / body / supporting_detail / cta_label","Claim ledger: exact claim → source ID + path","Open questions: [list]","Visual length budget: not estimated; requires selected layout."]
    lines += ["","## Brand knowledge status",f"- Candidate facts: {packet['brand_knowledge_review']['unverified_candidate_count']} (all unverified)",f"- Potential conflicts: {packet['brand_knowledge_review']['potential_conflict_count']} (must be resolved by a human)","- No candidate is automatically approved.","","## Required hand-back","Return structured JSON and readable Markdown. No code generation. Keep all approval flags false until reviewed."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    return {"json":str(jp),"markdown":str(mp),"packet":packet}
