"""Build a conservative, source-traceable brand knowledge candidate ledger.

This module extracts review candidates from docs-brand. It never approves facts,
resolves contradictions, or treats a source document as inherently authoritative.
"""
from __future__ import annotations

import hashlib
import json
import re
from datetime import datetime, timezone
from pathlib import Path

NUMBER_RE = re.compile(r"(?<![\w])[-+]?\d+(?:[.,]\d+)?")
WORD_RE = re.compile(r"[\w\u0600-\u06ff]+", re.UNICODE)
SENTENCE_SPLIT = re.compile(r"(?<=[.!?؟؛])\s+|\n+")
SIGNAL_TERMS = {
    "fa": ("است", "هست", "می‌باشد", "تولید", "ظرفیت", "دارای", "شامل", "عرضه", "ارائه", "تأسیس", "فعالیت", "گواهی", "استاندارد", "مجهز", "واقع", "تلفن", "آدرس", "درصد", "میکرون", "تن", "کیلوگرم"),
    "en": (" is ", " are ", " has ", " have ", "produces", "manufactures", "capacity", "certified", "certificate", "standard", "located", "founded", "phone", "address", "ton", "kg", "micron", "%"),
}
STOP = {
    "این", "آن", "برای", "با", "از", "در", "به", "را", "که", "می", "شود", "است", "هست", "بود", "باشد", "دارای", "شامل",
    "the", "and", "for", "with", "from", "that", "this", "are", "was", "were", "has", "have", "is", "of", "in", "on",
}
CATEGORY_TERMS = {
    "product_specification": ("محصول", "محصولات", "کالا", "مدل", "سری", "فیلم", "رول", "ورق", "کیسه", "بسته‌بندی", "product", "products", "model", "series", "film", "roll", "sheet", "bag", "packaging", "مشخصات", "ضخامت", "عرض", "طول", "میکرون", "micron", "thickness", "width", "length", "ldpe", "lldpe", "hdpe", "pe"),
    "capacity_or_output": ("ظرفیت", "تولید", "روزانه", "ماهانه", "سالانه", "تن", "کیلوگرم", "capacity", "production", "output", "ton", "kg"),
    "certification_or_standard": ("گواهی", "استاندارد", "مجوز", "تأییدیه", "certified", "certificate", "standard", "license"),
    "company_identity": ("شرکت", "گروه", "نام رسمی", "تأسیس", "مدیرعامل", "company", "group", "founded", "ceo"),
    "contact_or_location": ("تلفن", "تماس", "آدرس", "نشانی", "ایمیل", "موبایل", "phone", "address", "email", "mobile", "located"),
    "commercial_claim": ("بهترین", "بزرگترین", "پیشرو", "تضمین", "سریع‌ترین", "برترین", "best", "largest", "leading", "guarantee", "fastest"),
}


def _load_docs(path):
    try:
        value = json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return []
    return value if isinstance(value, list) else []


def _digits(value):
    table = str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", "01234567890123456789")
    return value.translate(table)


def _category(sentence):
    folded = sentence.casefold()
    for category, terms in CATEGORY_TERMS.items():
        if any(term.casefold() in folded for term in terms):
            return category
    return "general_statement"


def _tokens(sentence):
    return {x.casefold() for x in WORD_RE.findall(sentence) if len(x) > 1 and x.casefold() not in STOP and not x.isdigit()}


def _numbers(sentence):
    normalized = _digits(sentence)
    values = []
    for match in NUMBER_RE.finditer(normalized):
        raw = match.group(0).replace(",", ".")
        try:
            number = float(raw)
        except ValueError:
            continue
        tail = normalized[match.end():match.end() + 18].strip().casefold()
        unit = next((u for u in ("میکرون", "micron", "mm", "cm", "kg", "کیلوگرم", "تن", "ton", "%", "درصد", "سال", "روز") if tail.startswith(u)), "")
        values.append({"value": number, "unit": unit})
    return values


def _source_hash(path, text):
    return hashlib.sha256((path + "\0" + text).encode("utf-8")).hexdigest()


def _candidate_key(sentence):
    return " ".join(sorted(_tokens(sentence)))


def _similarity(left, right):
    a, b = _tokens(left), _tokens(right)
    return len(a & b) / max(1, len(a | b))


def _heading_context(text, line_no):
    """Return the explicit Markdown heading path preceding a source line."""
    stack = []
    for current_line, raw in enumerate(text.splitlines(), 1):
        if current_line > line_no:
            break
        match = re.match(r"^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$", raw)
        if not match:
            continue
        level = len(match.group(1))
        title = match.group(2).strip()
        stack = [item for item in stack if item["level"] < level]
        stack.append({"level": level, "title": title})
    return [item["title"] for item in stack]


def _scope_signals(sentence):
    """Capture explicit scope qualifiers; never infer an unstated application."""
    folded = sentence.casefold()
    signals = []
    groups = {
        "application": ("کشاورزی", "علوفه", "یونجه", "ذرت", "بسته‌بندی", "agriculture", "forage", "alfalfa", "corn", "packaging"),
        "operating_condition": ("دستی", "ماشینی", "صنعتی", "صادراتی", "manual", "machine", "industrial", "export"),
        "time_reference": ("فعلی", "در حال حاضر", "از سال", "تا سال", "current", "currently", "since", "until", "from", "as of"),
        "audience_or_market": ("داخلی", "خارجی", "مصرف‌کننده", "تولیدکننده", "domestic", "international", "consumer", "manufacturer"),
    }
    for kind, terms in groups.items():
        found = [term for term in terms if term.casefold() in folded]
        if found:
            signals.append({"type": kind, "explicit_terms": found})
    return signals


def _extract(doc):
    if not isinstance(doc, dict) or not isinstance(doc.get("text"), str):
        return []
    path = str(doc.get("path", "")).replace("\\", "/").lstrip("/")
    if not path or path.startswith("../") or "/../" in path:
        return []
    text = doc["text"]
    digest = _source_hash(path, text)
    candidates = []
    # Keep separator spans so source line numbers point to the actual sentence,
    # including multiple sentences on one line and CRLF/LF documents.
    boundaries = [0]
    boundaries.extend(match.end() for match in SENTENCE_SPLIT.finditer(text))
    boundaries.append(len(text))
    for index in range(len(boundaries) - 1):
        raw_start = boundaries[index]
        raw_end = boundaries[index + 1]
        raw = text[raw_start:raw_end]
        sentence = re.sub(r"^\s{0,3}(?:#{1,6}\s*|[-*+]\s+|\d+[.)]\s+)", "", raw).strip()
        if len(sentence) < 18:
            continue
        folded = sentence.casefold()
        has_signal = any(term in folded for group in SIGNAL_TERMS.values() for term in group)
        numbers = _numbers(sentence)
        category = _category(sentence)
        if not (numbers or has_signal or category != "general_statement"):
            continue
        line_no = text.count("\n", 0, raw_start) + 1
        candidates.append({
            "candidate_id": f"F{len(candidates)+1:04d}",
            "text": sentence[:1200],
            "category": category,
            "numbers": numbers,
            "source": {
                "path": "docs-brand/" + path,
                "line": line_no,
                "sha256": digest,
                "document_sha256": doc.get("sha256"),
            },
            "review_status": "unverified_candidate",
            "approval": False,
            "subject_context": _heading_context(text, line_no),
            "scope_signals": _scope_signals(sentence),
            "_topic": _candidate_key(sentence),
        })
    return candidates

def review_brand_knowledge(output_dir, candidate_id, decision, reason):
    """Persist a human decision bound to the exact current source hash."""
    if decision not in {"approved", "rejected"}:
        raise ValueError("Decision must be approved or rejected.")
    reason = str(reason or "").strip()
    if len(reason) < 12:
        raise ValueError("A review reason of at least 12 characters is required.")
    out = Path(output_dir)
    knowledge = json.loads((out / "brand-knowledge.json").read_text(encoding="utf-8"))
    candidate = next((item for item in knowledge.get("candidates", []) if item.get("candidate_id") == candidate_id), None)
    if candidate is None:
        raise ValueError(f"Unknown candidate ID: {candidate_id}")
    blocking_ids = {
        cid for conflict in knowledge.get("conflicts", [])
        if conflict.get("blocking", True) and conflict.get("status") != "resolved"
        for cid in conflict.get("candidate_ids", [])
    }
    if candidate_id in blocking_ids:
        raise ValueError("Candidate belongs to an unresolved blocking conflict; resolve the conflict first.")
    source = candidate.get("source", {})
    docs = _load_docs(out / "brand-docs-index.json")
    current = next((doc for doc in docs if isinstance(doc, dict) and "docs-brand/" + str(doc.get("path", "")).replace("\\", "/").lstrip("/") == source.get("path")), None)
    if not current or not isinstance(current.get("text"), str):
        raise ValueError("Source is unavailable. Rebuild brand-knowledge before reviewing.")
    current_hash = _source_hash(str(current.get("path", "")).replace("\\", "/").lstrip("/"), current["text"])
    if current_hash != source.get("sha256"):
        raise ValueError("Source changed. Rebuild brand-knowledge before reviewing this candidate.")
    review_path = out / "brand-knowledge-reviews.json"
    try:
        ledger = json.loads(review_path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        ledger = {"schema_version": 1, "reviews": []}
    reviews = ledger.get("reviews", [])
    if not isinstance(reviews, list):
        reviews = []
    record = {
        "candidate_id": candidate_id, "decision": decision, "reason": reason,
        "source_path": source.get("path"), "source_sha256": source.get("sha256"),
        "candidate_text_sha256": hashlib.sha256(candidate.get("text", "").encode("utf-8")).hexdigest(),
        "reviewed_at": datetime.now(timezone.utc).isoformat(),
    }
    reviews = [item for item in reviews if not (item.get("candidate_id") == candidate_id and item.get("source_sha256") == source.get("sha256"))]
    reviews.append(record)
    ledger["reviews"] = reviews
    review_path.write_text(json.dumps(ledger, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return record


def resolve_brand_conflict(output_dir, conflict_id, decision, reason, selected_candidate_id=None):
    """Record an explicit human resolution tied to both exact source statements."""
    decisions = {"distinguish", "prefer_first", "prefer_second", "neither_verified"}
    if decision not in decisions:
        raise ValueError("Decision must be distinguish, prefer_first, prefer_second, or neither_verified.")
    reason = str(reason or "").strip()
    if len(reason) < 20:
        raise ValueError("A conflict resolution reason of at least 20 characters is required.")
    out = Path(output_dir)
    knowledge = json.loads((out / "brand-knowledge.json").read_text(encoding="utf-8"))
    conflict = next((item for item in knowledge.get("conflicts", []) if item.get("conflict_id") == conflict_id), None)
    if conflict is None:
        raise ValueError(f"Unknown conflict ID: {conflict_id}")
    ids = conflict.get("candidate_ids", [])
    candidates = {item.get("candidate_id"): item for item in knowledge.get("candidates", [])}
    if len(ids) != 2 or any(candidate_id not in candidates for candidate_id in ids):
        raise ValueError("Conflict candidates are missing; rebuild the brand knowledge ledger.")
    if decision in {"prefer_first", "prefer_second"}:
        expected = ids[0] if decision == "prefer_first" else ids[1]
        if selected_candidate_id and selected_candidate_id != expected:
            raise ValueError("Selected candidate does not match the chosen conflict decision.")
        selected_candidate_id = expected
    elif selected_candidate_id:
        raise ValueError("A selected candidate is only valid with prefer_first or prefer_second.")
    signatures = [
        {
            "candidate_id": candidate_id,
            "source_path": candidates[candidate_id]["source"]["path"],
            "source_sha256": candidates[candidate_id]["source"]["sha256"],
            "candidate_text_sha256": hashlib.sha256(candidates[candidate_id].get("text", "").encode("utf-8")).hexdigest(),
        }
        for candidate_id in ids
    ]
    ledger_path = out / "brand-knowledge-conflict-resolutions.json"
    try:
        ledger = json.loads(ledger_path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        ledger = {"schema_version": 1, "resolutions": []}
    resolutions = ledger.get("resolutions", [])
    if not isinstance(resolutions, list):
        resolutions = []
    record = {
        "conflict_id": conflict_id, "decision": decision, "reason": reason,
        "selected_candidate_id": selected_candidate_id, "candidate_signatures": signatures,
        "resolved_at": datetime.now(timezone.utc).isoformat(),
    }
    resolutions = [item for item in resolutions if item.get("conflict_id") != conflict_id]
    resolutions.append(record)
    ledger["resolutions"] = resolutions
    ledger_path.write_text(json.dumps(ledger, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return record


def build_brand_knowledge(output_dir):
    out = Path(output_dir)
    docs_path = out / "brand-docs-index.json"
    docs = _load_docs(docs_path)
    candidates = []
    document_warnings = []
    for doc in docs:
        if not isinstance(doc, dict):
            continue
        if doc.get("error") or not isinstance(doc.get("text"), str):
            document_warnings.append({
                "source_path": "docs-brand/" + str(doc.get("path", "")),
                "warning": doc.get("error") or doc.get("warning") or "Document text is unavailable; not included.",
            })
            continue
        candidates.extend(_extract(doc))
    # Candidate IDs are ledger-global, not document-local. Stable unique IDs
    # are required for conflict links and downstream page-section matching.
    for candidate_index, candidate in enumerate(candidates, 1):
        candidate["candidate_id"] = f"F{candidate_index:04d}"

    conflicts = []
    seen_pairs = set()
    for left_index, left in enumerate(candidates):
        if not left["numbers"]:
            continue
        for right in candidates[left_index + 1:]:
            if not right["numbers"] or left["source"]["sha256"] == right["source"]["sha256"] and left["source"]["line"] == right["source"]["line"]:
                continue
            if _similarity(left["text"], right["text"]) < 0.55:
                continue
            left_values = {(n["value"], n["unit"]) for n in left["numbers"]}
            right_values = {(n["value"], n["unit"]) for n in right["numbers"]}
            if left_values == right_values:
                continue
            pair = tuple(sorted((left["candidate_id"], right["candidate_id"])))
            if pair in seen_pairs:
                continue
            seen_pairs.add(pair)
            conflicts.append({
                "conflict_id": f"C{len(conflicts)+1:04d}",
                "type": "similar_statement_different_numeric_values",
                "candidate_ids": list(pair),
                "source_paths": [left["source"]["path"], right["source"]["path"]],
                "statements": [left["text"], right["text"]],
                "numeric_values": [left["numbers"], right["numbers"]],
                "similarity": round(_similarity(left["text"], right["text"]), 4),
                "status": "requires_human_resolution",
                "resolution": None,
                "blocking": True,
            })

    review_file = out / "brand-knowledge-reviews.json"
    try:
        review_ledger = json.loads(review_file.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        review_ledger = {}
    review_by_key = {
        (item.get("source_path"), item.get("source_sha256"), item.get("candidate_text_sha256")): item
        for item in review_ledger.get("reviews", [])
        if isinstance(item, dict)
    } if isinstance(review_ledger.get("reviews", []), list) else {}
    resolution_path = out / "brand-knowledge-conflict-resolutions.json"
    try:
        resolution_ledger = json.loads(resolution_path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        resolution_ledger = {}
    resolution_by_id = {
        item.get("conflict_id"): item
        for item in resolution_ledger.get("resolutions", [])
        if isinstance(item, dict)
    } if isinstance(resolution_ledger.get("resolutions", []), list) else {}
    for conflict in conflicts:
        saved = resolution_by_id.get(conflict["conflict_id"])
        if not saved:
            continue
        current_signatures = []
        by_id = {item["candidate_id"]: item for item in candidates}
        for candidate_id in conflict["candidate_ids"]:
            item = by_id[candidate_id]
            current_signatures.append({
                "candidate_id": candidate_id,
                "source_path": item["source"]["path"],
                "source_sha256": item["source"]["sha256"],
                "candidate_text_sha256": hashlib.sha256(item.get("text", "").encode("utf-8")).hexdigest(),
            })
        if saved.get("candidate_signatures") == current_signatures:
            conflict["status"] = "resolved"
            conflict["blocking"] = False
            conflict["resolution"] = {
                "decision": saved.get("decision"),
                "reason": saved.get("reason"),
                "selected_candidate_id": saved.get("selected_candidate_id"),
                "resolved_at": saved.get("resolved_at"),
            }

    public_candidates = [{k: v for k, v in item.items() if not k.startswith("_")} for item in candidates]
    # Build an evidence-navigation map. Links mean shared explicit context,
    # not that one candidate proves another.
    section_index = {}
    category_index = {}
    for item in public_candidates:
        section_key = tuple(item.get("subject_context", []))
        if section_key:
            section_index.setdefault(" / ".join(section_key), []).append(item["candidate_id"])
        category_index.setdefault(item["category"], []).append(item["candidate_id"])
    knowledge_map = {
        "sections": [
            {"section": title, "candidate_ids": ids}
            for title, ids in sorted(section_index.items())
        ],
        "categories": [
            {"category": category, "candidate_ids": ids}
            for category, ids in sorted(category_index.items())
        ],
        "relationships": [],
        "relationship_policy": "Shared section/category/terms are navigation hints only, not factual equivalence or proof of product applicability.",
    }
    for index, left in enumerate(public_candidates):
        left_terms = _tokens(left["text"])
        for right in public_candidates[index + 1:]:
            shared = sorted(left_terms & _tokens(right["text"]))
            same_section = bool(left.get("subject_context")) and left.get("subject_context") == right.get("subject_context")
            if same_section or len(shared) >= 3:
                knowledge_map["relationships"].append({
                    "candidate_ids": [left["candidate_id"], right["candidate_id"]],
                    "basis": ["same_explicit_heading"] if same_section else ["shared_explicit_terms"],
                    "shared_terms": shared[:12],
                })
    conflicted_ids = {candidate_id for conflict in conflicts if conflict.get("blocking", True) for candidate_id in conflict["candidate_ids"]}
    for item in public_candidates:
        review = review_by_key.get((item["source"]["path"], item["source"]["sha256"], hashlib.sha256(item.get("text", "").encode("utf-8")).hexdigest()))
        if review and review.get("decision") in {"approved", "rejected"}:
            item["review_status"] = review["decision"]
            item["approval"] = review["decision"] == "approved"
            item["review"] = {key: review.get(key) for key in ("reason", "reviewed_at")}
        if item["candidate_id"] in conflicted_ids and item.get("review_status") != "rejected":
            item["review_status"] = "conflicted_requires_review"
            item["approval"] = False

    knowledge = {
        "schema_version": 1,
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "status": "review_required" if conflicts or public_candidates or document_warnings else "no_candidates_found",
        "source_policy": {
            "root": "docs-brand",
            "candidate_extraction": "Conservative heuristic sentence extraction; not semantic fact verification.",
            "source_hashes": "SHA-256 of source path and extracted document text, plus indexed document hash when available.",
            "automatic_approval": False,
            "automatic_conflict_resolution": False,
            "images_and_filenames_are_not_fact_sources": True,
        },
        "summary": {
            "documents_indexed": len(docs),
            "candidate_count": len(public_candidates),
            "conflict_count": len(conflicts),
            "documents_unreadable_or_skipped": len(document_warnings),
            "approved_candidate_count": sum(1 for item in public_candidates if item.get("approval") is True),
        },
        "candidates": public_candidates,
        "knowledge_map": knowledge_map,
        "conflicts": conflicts,
        "document_warnings": document_warnings,
        "review_policy": [
            "Every item is an unverified candidate, not an approved brand fact.",
            "Verify the cited source and exact line before approval.",
            "Resolve conflicts only with explicit human review and a documented reason; do not choose by file order or newest timestamp.",
            "When two sources differ in scope, product, date, unit, or condition, record that distinction instead of forcing a single value.",
            "Never infer company facts from photos, filenames, pixel analysis, design references, or the base site's identity.",
        ],
    }
    json_path = out / "brand-knowledge.json"
    md_path = out / "BRAND_KNOWLEDGE_REVIEW.md"
    json_path.write_text(json.dumps(knowledge, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    lines = [
        "# Brand knowledge review",
        "",
        f"- Status: {knowledge['status']}",
        f"- Documents indexed: {len(docs)}",
        f"- Unverified candidates: {len(public_candidates)}",
        f"- Potential numeric conflicts: {len(conflicts)}",
        "- Approved facts: 0 (this tool never auto-approves)",
        "",
        "> This is a review queue, not a verified knowledge base. Similar numeric statements are only potential conflicts.",
    ]
    for item in public_candidates:
        lines += ["", f"## {item['candidate_id']} — {item['category']} — {item['review_status']}",
                  item["text"], f"- Source: {item['source']['path']} (line {item['source']['line']})",
                  f"- Source text hash: {item['source']['sha256']}"]
        if item["numbers"]:
            lines.append(f"- Numeric values: {json.dumps(item['numbers'], ensure_ascii=False)}")
    for conflict in conflicts:
        lines += ["", f"## {conflict['conflict_id']} — potential conflict",
                  f"- Candidate IDs: {', '.join(conflict['candidate_ids'])}",
                  f"- Similarity: {conflict['similarity']}",
                  f"- Sources: {', '.join(conflict['source_paths'])}",
                  "- Resolution: HUMAN REVIEW REQUIRED; no value selected."]
    if document_warnings:
        lines += ["", "## Documents needing attention"]
        for warning in document_warnings:
            lines.append(f"- {warning['source_path']}: {warning['warning']}")
    lines += ["", "## Review rules"] + ["- " + rule for rule in knowledge["review_policy"]]
    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    return {"json": str(json_path), "markdown": str(md_path), "knowledge": knowledge}
