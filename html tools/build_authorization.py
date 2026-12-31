"""Hash-bound human authorization for the HTML compilation boundary."""
from __future__ import annotations
import hashlib
import json
from datetime import datetime, timezone
from pathlib import Path

REQUIRED_REVIEWS = (
    "claims_verified",
    "content_approved",
    "visual_reviewed",
    "warnings_reviewed",
    "html_generation_authorized",
)


def sha256_file(path):
    digest = hashlib.sha256()
    with Path(path).open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def _read(path):
    try:
        with Path(path).open("r", encoding="utf-8-sig") as stream:
            value = json.load(stream)
        return value if isinstance(value, dict) else None
    except (OSError, json.JSONDecodeError):
        return None


def _source_hashes(spec_path, site_root):
    try:
        spec = json.loads(Path(spec_path).read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise SystemExit(f"Cannot inspect specification sources: {exc}") from exc
    paths = set()

    def visit(value):
        if isinstance(value, dict):
            for key, item in value.items():
                if key == "source" and isinstance(item, str):
                    paths.add(item)
                elif key == "sources" and isinstance(item, list):
                    paths.update(x for x in item if isinstance(x, str))
                else:
                    visit(item)
        elif isinstance(value, list):
            for item in value:
                visit(item)

    visit(spec)
    if paths and not site_root:
        raise SystemExit("Brand source hashes require the configured site root.")
    root = (Path(site_root).resolve() / "docs-brand").resolve() if site_root else None
    hashes = {}
    for raw in sorted(paths):
        normalized = raw.replace("\\", "/")
        if not normalized or normalized.startswith("/") or ".." in Path(normalized).parts or ":" in normalized:
            raise SystemExit(f"Unsafe docs-brand source path in specification: {raw}")
        candidate = (root / normalized).resolve()
        try:
            candidate.relative_to(root)
        except ValueError:
            raise SystemExit(f"Source resolves outside docs-brand: {raw}")
        if not candidate.is_file():
            raise SystemExit(f"Referenced docs-brand source is missing: {raw}")
        hashes[normalized] = sha256_file(candidate)
    return hashes


def create_approval_template(output_dir, page_name, spec_path, approval_path=None, site_root=""):
    stem = Path(page_name).stem
    pages = Path(output_dir) / "pages"
    spec = Path(spec_path)
    quality_path = pages / f"{stem}.quality-review.json"
    if not spec.is_file():
        raise SystemExit(f"Page specification missing: {spec}")
    quality = _read(quality_path)
    if quality is None:
        raise SystemExit(f"Quality review missing or invalid: {quality_path}. Run quality-review first.")
    if Path(str(quality.get("page", ""))).stem != stem:
        raise SystemExit("Quality review belongs to a different page.")
    target = Path(approval_path) if approval_path else pages / f"{stem}.build-approval.json"
    target.parent.mkdir(parents=True, exist_ok=True)
    template = {
        "schema_version": 1,
        "page": page_name,
        "spec_sha256": sha256_file(spec),
        "quality_review_sha256": sha256_file(quality_path),
        "brand_source_sha256": _source_hashes(spec, site_root),
        "created_at": datetime.now(timezone.utc).isoformat(),
        "human_review": {key: False for key in REQUIRED_REVIEWS},
        "reviewer": "",
        "instruction": "A human must inspect the exact spec and quality report, then explicitly set each review flag to true. Any change to either file invalidates this record."
    }
    target.write_text(json.dumps(template, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return {"approval_template": str(target), "page": page_name,
            "spec_sha256": template["spec_sha256"],
            "quality_review_sha256": template["quality_review_sha256"],
            "brand_sources_bound": len(template["brand_source_sha256"]),
            "human_approval_granted": False}


def validate_build_authorization(output_dir, page_name, spec_path, approval_path, site_root=""):
    stem = Path(page_name).stem
    pages = Path(output_dir) / "pages"
    quality_path = pages / f"{stem}.quality-review.json"
    quality = _read(quality_path)
    if quality is None:
        raise SystemExit(f"Build blocked: quality review missing or invalid: {quality_path}")
    if Path(str(quality.get("page", ""))).stem != stem:
        raise SystemExit("Build blocked: quality review belongs to a different page.")
    summary = quality.get("summary", {})
    if not isinstance(summary, dict) or summary.get("errors") != 0:
        raise SystemExit("Build blocked: quality review has errors or an invalid summary.")
    if quality.get("status") != "heuristic_review_requires_human_editor":
        raise SystemExit("Build blocked: unexpected quality-review status.")
    approval = _read(approval_path)
    if approval is None:
        raise SystemExit(f"Build blocked: human approval record missing or invalid: {approval_path}")
    if approval.get("schema_version") != 1 or approval.get("page") != page_name:
        raise SystemExit("Build blocked: approval schema or page does not match.")
    expected_spec = sha256_file(spec_path)
    expected_quality = sha256_file(quality_path)
    if approval.get("spec_sha256") != expected_spec:
        raise SystemExit("Build blocked: page specification changed after human review; regenerate approval template.")
    if approval.get("quality_review_sha256") != expected_quality:
        raise SystemExit("Build blocked: quality report changed after human review; regenerate approval template.")
    expected_sources = _source_hashes(spec_path, site_root)
    if approval.get("brand_source_sha256") != expected_sources:
        raise SystemExit("Build blocked: one or more docs-brand sources changed after human review; regenerate approval template.")
    reviews = approval.get("human_review")
    if not isinstance(reviews, dict):
        raise SystemExit("Build blocked: human_review section is missing.")
    missing = [key for key in REQUIRED_REVIEWS if reviews.get(key) is not True]
    if missing:
        raise SystemExit("Build blocked: explicit human approvals missing: " + ", ".join(missing))
    if not isinstance(approval.get("reviewer"), str) or not approval["reviewer"].strip():
        raise SystemExit("Build blocked: reviewer identity/role must be recorded.")
    return {"authorized": True, "spec_sha256": expected_spec,
            "quality_review_sha256": expected_quality,
            "reviewer": approval["reviewer"]}
