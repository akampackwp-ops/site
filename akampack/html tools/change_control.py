"""Guarded, reversible patch staging for page HTML and isolated per-page *-new code blocks."""
from __future__ import annotations
import difflib
import hashlib
import json
import os
import re
import stat
import tempfile
from datetime import datetime, timezone
from pathlib import Path

ASSET_MARKERS = {
    "style-new.css": ("/* {name} */", "/* END {name} */"),
    "rtl-new.css": ("/* {name} */", "/* END {name} */"),
    "page-new.css": ("/* {name} */", "/* END {name} */"),
    "script-new.js": ("// {name}", "// END {name}"),
    "page-new.js": ("// {name}", "// END {name}"),
}

def _sha(text):
    return hashlib.sha256(text.encode("utf-8")).hexdigest()

def _load(path):
    try:
        return json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise SystemExit(f"Cannot read valid JSON file {path}: {exc}") from exc

def _safe_target(output_root, page_name, relative):
    out = Path(output_root).resolve()
    rel = Path(str(relative).replace("\\", "/"))
    if rel.is_absolute() or ".." in rel.parts:
        raise ValueError("Target path must be relative and cannot traverse directories.")
    if rel.parts == ("pages", page_name):
        target = out / rel
        scope = "html"
    elif len(rel.parts) == 1 and rel.name in ASSET_MARKERS:
        target = out / rel.name
        scope = "asset"
    else:
        raise ValueError("Only output/pages/<this-page>.html and the five approved *-new files are allowed.")
    if target.is_symlink():
        raise ValueError("Symbolic-link targets are not allowed.")
    try:
        target.resolve().relative_to(out)
    except ValueError as exc:
        raise ValueError("Target escapes output directory.") from exc
    if not target.is_file():
        raise ValueError(f"Target file does not exist: {rel.as_posix()}")
    return target, scope, rel.as_posix()

def _page_block(text, filename, page_name):
    start_template, end_template = ASSET_MARKERS[filename]
    start, end = start_template.format(name=page_name), end_template.format(name=page_name)
    if text.count(start) != 1 or text.count(end) != 1:
        raise ValueError(f"Expected exactly one isolated block for {page_name} in {filename}.")
    a = text.index(start) + len(start)
    b = text.index(end)
    if b < a:
        raise ValueError(f"Page block markers are out of order in {filename}.")
    return a, b

def build_change_plan(output_root, page_name, changes_path, plan_path):
    changes_doc = _load(changes_path)
    changes = changes_doc.get("changes") if isinstance(changes_doc, dict) else None
    if not isinstance(changes, list) or not changes:
        raise SystemExit("Change specification must contain a non-empty 'changes' array.")
    out = Path(output_root).resolve()
    page = Path(page_name).name
    if page != page_name or not page.lower().endswith(".html"):
        raise SystemExit("Page name must be a simple HTML filename.")
    results, diffs = [], []
    seen = set()
    for number, item in enumerate(changes, 1):
        record = {"change_id": item.get("id", f"C{number:02d}"), "issue_ids": item.get("issue_ids", []),
                  "rationale": item.get("rationale", ""), "status": "rejected"}
        try:
            if not isinstance(item, dict):
                raise ValueError("Each change must be a JSON object.")
            target, scope, rel = _safe_target(out, page, item.get("target_file", ""))
            original, replacement = item.get("original_text"), item.get("replacement_text")
            if not isinstance(original, str) or not original or not isinstance(replacement, str):
                raise ValueError("Both non-empty original_text and string replacement_text are required.")
            if original == replacement:
                raise ValueError("Replacement is identical to original.")
            content = target.read_text(encoding="utf-8")
            searchable = content
            offset = 0
            if scope == "asset":
                a, b = _page_block(content, target.name, page)
                searchable = content[a:b]
                offset = a
            count = searchable.count(original)
            if count != 1:
                raise ValueError(f"Original text must match exactly once in allowed scope; found {count}.")
            key = (rel, original)
            if key in seen:
                raise ValueError("Duplicate/overlapping change targets are not allowed in one plan.")
            seen.add(key)
            changed = searchable.replace(original, replacement, 1)
            after = content[:offset] + changed + content[offset + len(searchable):] if scope == "asset" else changed
            diff = "".join(difflib.unified_diff(
                content.splitlines(True), after.splitlines(True),
                fromfile=f"before/{rel}", tofile=f"after/{rel}"
            ))
            results.append({
                **record, "status": "ready", "target_file": rel, "scope": scope,
                "original_text": original, "replacement_text": replacement,
                "source_sha256": _sha(content), "result_sha256": _sha(after),
                "diff": diff
            })
            diffs.append(diff)
        except (ValueError, OSError) as exc:
            record["reason"] = str(exc)
            results.append(record)

    plan = {
        "schema_version": 1, "created_at": datetime.now(timezone.utc).isoformat(),
        "page": page, "status": "ready_for_explicit_approval" if results and all(x["status"] == "ready" for x in results) else "contains_rejected_changes",
        "changes": results, "approval_required": True, "applied": False,
        "safety": {
            "source_assets_untouched": True, "only_page_html_or_isolated_page_blocks": True,
            "exact_match_required": True, "source_hash_precondition": True,
            "backup_before_write": True, "rollback_supported": True
        }
    }
    plan_file = Path(plan_path)
    plan_file.parent.mkdir(parents=True, exist_ok=True)
    plan_file.write_text(json.dumps(plan, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    diff_file = plan_file.with_suffix(".diff")
    diff_file.write_text("\n".join(diffs), encoding="utf-8")
    return {"plan": plan, "plan_path": str(plan_file), "diff_path": str(diff_file)}

def _atomic_write_bytes(target, data):
    """Replace one file atomically using a temporary file on the same filesystem."""
    target = Path(target)
    target.parent.mkdir(parents=True, exist_ok=True)
    mode = stat.S_IMODE(target.stat().st_mode) if target.exists() else None
    fd, temp_name = tempfile.mkstemp(prefix=f".{target.name}.", suffix=".tmp", dir=target.parent)
    temp = Path(temp_name)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        if mode is not None:
            os.chmod(temp, mode)
        os.replace(temp, target)
    finally:
        try:
            temp.unlink()
        except FileNotFoundError:
            pass

def apply_change_plan(output_root, plan_path, approved=False):
    if not approved:
        raise SystemExit("Refusing to apply changes without the explicit --approve flag.")
    plan = _load(plan_path)
    if plan.get("applied"):
        raise SystemExit("This plan has already been applied.")
    changes = plan.get("changes", [])
    if not changes or any(x.get("status") != "ready" for x in changes):
        raise SystemExit("Plan contains rejected changes; rebuild a clean plan before applying.")
    out = Path(output_root).resolve()
    page = plan.get("page", "")
    prepared, current_by_path = {}, {}
    for item in changes:
        target, scope, rel = _safe_target(out, page, item["target_file"])
        current = target.read_text(encoding="utf-8")
        if _sha(current) != item.get("source_sha256"):
            raise SystemExit(f"Source changed since planning; refusing stale patch: {rel}")
        current_by_path.setdefault(rel, current)
        if rel not in prepared:
            prepared[rel] = current
        content = prepared[rel]
        searchable = content
        offset = 0
        if scope == "asset":
            a, b = _page_block(content, target.name, page)
            searchable, offset = content[a:b], a
        if searchable.count(item["original_text"]) != 1:
            raise SystemExit(f"Patch anchor no longer matches uniquely: {rel}")
        updated = searchable.replace(item["original_text"], item["replacement_text"], 1)
        prepared[rel] = content[:offset] + updated + content[offset + len(searchable):] if scope == "asset" else updated

    backups = []
    backup_root = out / "change-backups" / datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    staged = {}
    replaced = []
    try:
        for rel, new_content in prepared.items():
            target = out / rel
            backup = backup_root / rel
            backup.parent.mkdir(parents=True, exist_ok=True)
            original_bytes = target.read_bytes()
            backup.write_bytes(original_bytes)
            backup_bytes = backup.read_bytes()
            backups.append({"target_file": rel, "backup_file": str(backup), "backup_sha256": hashlib.sha256(backup_bytes).hexdigest(), "applied_sha256": _sha(new_content)})
            fd, temp_name = tempfile.mkstemp(prefix=f".{target.name}.", suffix=".staged", dir=target.parent)
            temp = Path(temp_name)
            staged[rel] = temp
            mode = stat.S_IMODE(target.stat().st_mode)
            try:
                with os.fdopen(fd, "wb") as stream:
                    stream.write(new_content.encode("utf-8"))
                    stream.flush()
                    os.fsync(stream.fileno())
                os.chmod(temp, mode)
            except Exception:
                try:
                    temp.unlink()
                except FileNotFoundError:
                    pass
                raise
    except Exception:
        for temp in staged.values():
            try:
                temp.unlink()
            except FileNotFoundError:
                pass
        raise
    try:
        for rel, temp in staged.items():
            os.replace(temp, out / rel)
            replaced.append(rel)
    except Exception as exc:
        restore_errors = []
        backup_by_rel = {item["target_file"]: Path(item["backup_file"]) for item in backups}
        for rel in reversed(replaced):
            try:
                _atomic_write_bytes(out / rel, backup_by_rel[rel].read_bytes())
            except Exception as restore_exc:
                restore_errors.append(f"{rel}: {restore_exc}")
        if restore_errors:
            raise SystemExit(
                f"Patch application failed ({exc}); automatic restoration also failed: "
                + "; ".join(restore_errors)
                + f". Verified backups remain in {backup_root}."
            ) from exc
        raise SystemExit(
            f"Patch application failed ({exc}); {len(replaced)} replaced file(s) were restored from verified backups."
        ) from exc
    finally:
        for temp in staged.values():
            try:
                temp.unlink()
            except FileNotFoundError:
                pass
    plan["applied"] = True
    plan["applied_at"] = datetime.now(timezone.utc).isoformat()
    plan["backups"] = backups
    plan["status"] = "applied_with_backups"
    Path(plan_path).write_text(json.dumps(plan, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return {"status": plan["status"], "files_changed": list(prepared), "backups": backups}

def rollback_change_plan(output_root, plan_path):
    plan = _load(plan_path)
    if not plan.get("applied") or not plan.get("backups"):
        raise SystemExit("This plan has no recorded applied backups to restore.")
    out = Path(output_root).resolve()
    restored = []
    validated = []
    # Validate every target and backup before writing any file. This prevents a
    # late conflict from leaving a multi-file rollback only partly completed.
    for item in plan["backups"]:
        rel = item["target_file"]
        target, _, _ = _safe_target(out, plan["page"], rel)
        backup = Path(item["backup_file"]).resolve()
        try:
            backup.relative_to((out / "change-backups").resolve())
        except ValueError as exc:
            raise SystemExit(f"Backup path escapes the backup directory: {rel}") from exc
        if not backup.is_file() or hashlib.sha256(backup.read_bytes()).hexdigest() != item["backup_sha256"]:
            raise SystemExit(f"Backup is missing or has changed; refusing rollback: {rel}")
        if _sha(target.read_text(encoding="utf-8")) != item.get("applied_sha256"):
            raise SystemExit(f"Target changed after patch; refusing to overwrite newer work during rollback: {rel}")
        validated.append((rel, target, backup.read_bytes()))
    for rel, target, original_bytes in validated:
        target.write_bytes(original_bytes)
        restored.append(rel)
    plan["applied"] = False
    plan["rolled_back_at"] = datetime.now(timezone.utc).isoformat()
    plan["status"] = "rolled_back"
    Path(plan_path).write_text(json.dumps(plan, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return {"status": plan["status"], "restored": restored}
