"""Human-guided, section-level composition of reviewed layout concepts.

Only visual variant fields are merged. Source content, assets, claims, order and metadata
remain byte-for-byte equivalent at the JSON data-model level.
"""
from __future__ import annotations
import copy, hashlib, json
from pathlib import Path

ALLOWED_CONCEPTS={"narrative","image-led","conversion"}

def _load_json(path,label):
    try: return json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError,json.JSONDecodeError) as exc: raise ValueError(f"Cannot read {label}: {exc}") from exc

def _without_variants(spec):
    value=copy.deepcopy(spec)
    for section in value.get("sections",[]):
        if isinstance(section,dict): section.pop("variant",None)
    return value

def _concept_specs(report_path,report,source):
    report_dir=Path(report_path).resolve().parent
    concepts={}
    for item in report.get("concepts",[]):
        key=item.get("id")
        if key not in ALLOWED_CONCEPTS or key in concepts: raise ValueError("Concept report has an unknown or duplicate concept.")
        spec_path=Path(item.get("spec_path","")).resolve()
        try: spec_path.relative_to(report_dir)
        except ValueError: raise ValueError("Concept spec path escapes the concept report directory.")
        if spec_path.is_symlink() or not spec_path.is_file(): raise ValueError(f"Concept spec is missing or unsafe: {key}.")
        candidate=_load_json(spec_path,f"{key} concept spec")
        if _without_variants(candidate)!=_without_variants(source):
            raise ValueError(f"{key} concept changed content or structure outside visual variants.")
        concepts[key]=candidate
    if set(concepts)!=ALLOWED_CONCEPTS: raise ValueError("All three reviewed concepts are required.")
    return concepts

def compose_evolved_layout(source_spec_path,concept_report_path,feedback_path,output_dir,expected_page=None):
    source_path=Path(source_spec_path).resolve()
    source=_load_json(source_path,"source page specification")
    if not isinstance(source,dict) or not isinstance(source.get("sections"),list) or not source["sections"]:
        raise ValueError("Source page spec must contain a non-empty sections array.")
    page=Path(expected_page or source_path.stem).name
    if expected_page and Path(page).name!=expected_page: raise ValueError("Invalid expected page name.")
    report_path=Path(concept_report_path).resolve()
    report=_load_json(report_path,"layout concept report")
    if report.get("page")!=page: raise ValueError(f"Concept report page mismatch: expected {page}, got {report.get('page')}.")
    feedback=_load_json(feedback_path,"human layout feedback")
    if not isinstance(feedback,dict) or not isinstance(feedback.get("section_choices"),dict):
        raise ValueError("Feedback must include a section_choices object.")
    concepts=_concept_specs(report_path,report,source)
    choices=feedback["section_choices"]
    valid_keys={str(i) for i in range(1,len(source["sections"])+1)}
    unknown=set(choices)-valid_keys
    if unknown: raise ValueError("Feedback contains unknown section indexes: "+", ".join(sorted(unknown)))
    evolved=copy.deepcopy(source)
    changes=[]
    for i,section in enumerate(evolved["sections"],1):
        if not isinstance(section,dict): raise ValueError(f"Source section {i} is not an object.")
        choice=choices.get(str(i),"source")
        if choice not in ALLOWED_CONCEPTS|{"source"}:
            raise ValueError(f"Invalid concept choice for section {i}: {choice}.")
        old=section.get("variant")
        if choice=="source":
            new=old
        else:
            candidate=concepts[choice]["sections"][i-1]
            new=candidate.get("variant")
            if new is None: section.pop("variant",None)
            else: section["variant"]=new
        if choice=="source":
            if old is None: section.pop("variant",None)
            else: section["variant"]=old
        changes.append({"section_index":i,"section_type":section.get("type"),
            "selected_from":choice,"variant_before":old,"variant_after":new,
            "changed":old!=new})
    if _without_variants(evolved)!=_without_variants(source):
        raise ValueError("Internal safety check failed: non-visual source data changed.")
    out=Path(output_dir).resolve()
    out.mkdir(parents=True,exist_ok=True)
    stem=Path(page).stem
    spec_out=out/f"{stem}.evolved.spec.json"
    report_out=out/f"{stem}.layout-evolution.json"
    if spec_out.exists() or report_out.exists():
        raise FileExistsError("Evolution output already exists; choose a new output directory or archive the prior iteration.")
    source_hash=hashlib.sha256(source_path.read_bytes()).hexdigest()
    spec_out.write_text(json.dumps(evolved,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    result={"schema_version":1,"page":page,"source_spec":str(source_path),
        "source_sha256":source_hash,"concept_report":str(report_path),"feedback_file":str(Path(feedback_path).resolve()),
        "evolved_spec":str(spec_out),"changes":changes,
        "preservation":{"content_and_metadata_unchanged":True,"section_order_unchanged":True,
            "images_and_asset_paths_unchanged":True,"claim_sources_unchanged":True,
            "only_visual_variant_fields_changed":True},
        "status":"evolved_spec_created_requires_human_review",
        "approval":{"feedback_confirmed":True,"evolved_spec_reviewed":False,
            "browser_review_completed":False,"production_generation_authorized":False},
        "limitations":["The tool combines only supported per-section visual variants; it does not invent components, reorder sections, rewrite copy or assign new images.",
            "Human feedback is treated as a design preference, not proof that a concept is visually or commercially superior.",
            "The generated spec must be rebuilt and audited in isolated preview files before production use."]}
    report_out.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    return result
