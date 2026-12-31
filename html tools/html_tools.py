#!/usr/bin/env python3
"""Local workspace bootstrapper for the HTML Tools workflow (Python stdlib only)."""
from __future__ import annotations
import argparse, hashlib, json, os, shutil
from datetime import datetime, timezone
from pathlib import Path

TOOL_DIR = Path(__file__).resolve().parent


def repository_root():
    """Repository root; HTML Tools lives beside the site folders."""
    return TOOL_DIR.parent


def default_base_site_root():
    """The original AkamPack site is a technical reference, not the tool's parent."""
    return repository_root() / "akampack"


def _merge_legacy_directory(source, destination, conflicts):
    """Move missing local state without overwriting files already in the new tool folder."""
    destination.mkdir(parents=True, exist_ok=True)
    for child in sorted(source.iterdir(), key=lambda item: item.name.lower()):
        target = destination / child.name
        if child.is_symlink():
            conflicts.append(str(child))
        elif child.is_dir():
            if target.exists() and not target.is_dir():
                conflicts.append(str(child))
            else:
                _merge_legacy_directory(child, target, conflicts)
        elif target.exists():
            conflicts.append(str(child))
        else:
            shutil.move(str(child), str(target))
    try:
        source.rmdir()
    except OSError:
        pass


def _rewrite_workspace_pointer(config_path, old_workspace_root, new_workspace_root):
    try:
        config = json.loads(config_path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return
    raw = config.get("workspace_dir")
    if not isinstance(raw, str) or not raw.strip():
        return
    candidate = Path(raw).expanduser()
    try:
        relative = candidate.relative_to(old_workspace_root)
    except ValueError:
        return
    config["workspace_dir"] = str(new_workspace_root / relative)
    write_json(config_path, config)


def migrate_legacy_workspace():
    """Migrate ignored local state from the former akampack/html tools location."""
    legacy_dir = repository_root() / "akampack" / "html tools"
    if legacy_dir.resolve() == TOOL_DIR.resolve() or not legacy_dir.is_dir():
        return []
    conflicts = []
    for name in ("references", "images", "output", "workspaces"):
        source = legacy_dir / name
        destination = TOOL_DIR / name
        if source.is_dir() and not source.is_symlink():
            _merge_legacy_directory(source, destination, conflicts)
        elif source.exists() or source.is_symlink():
            conflicts.append(str(source))
    old_project = legacy_dir / "project.json"
    new_project = TOOL_DIR / "project.json"
    if old_project.is_file() and not old_project.is_symlink():
        if not new_project.exists():
            shutil.move(str(old_project), str(new_project))
        else:
            conflicts.append(str(old_project))
    old_workspaces = legacy_dir / "workspaces"
    new_workspaces = TOOL_DIR / "workspaces"
    if new_project.is_file():
        _rewrite_workspace_pointer(new_project, old_workspaces, new_workspaces)
    if new_workspaces.is_dir():
        for project_file in new_workspaces.glob("*/project.json"):
            _rewrite_workspace_pointer(project_file, old_workspaces, new_workspaces)
    try:
        legacy_dir.rmdir()
    except OSError:
        pass
    if conflicts:
        print("Legacy HTML Tools data was preserved where destinations already existed or symlinks were found:")
        for path in conflicts:
            print(f"  - {path}")
    if not legacy_dir.exists():
        print(f"Migrated legacy local HTML Tools data into: {TOOL_DIR}")
    return conflicts


WORKSPACE_DIRS = ("references", "output")
IMAGE_EXTENSIONS = {".jpg", ".jpeg", ".png", ".webp", ".avif", ".gif", ".svg"}
SKIP_DIRS = {".git", "node_modules", "__pycache__", ".venv", "venv", "dist", "build"}
MAX_DOC_BYTES = 2_000_000

def sha256(path):
    h = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()

def safe_files(root):
    if not root.exists():
        return
    for current, dirs, files in os.walk(root, followlinks=False):
        dirs[:] = sorted(d for d in dirs if d not in SKIP_DIRS and not (Path(current) / d).is_symlink())
        for name in sorted(files):
            path = Path(current) / name
            if path.is_symlink() or not path.is_file():
                continue
            yield path

def inventory(root, extensions=None):
    items = []
    if not root.is_dir():
        return items
    for path in safe_files(root):
        if extensions and path.suffix.lower() not in extensions:
            continue
        try:
            items.append({"path": path.relative_to(root).as_posix(), "bytes": path.stat().st_size, "sha256": sha256(path)})
        except OSError as exc:
            items.append({"path": path.relative_to(root).as_posix(), "error": str(exc)})
    return items

def read_brand_docs(root):
    docs = []
    if not root.is_dir():
        return docs
    for path in safe_files(root):
        if path.suffix.lower() not in {".md", ".txt"}:
            continue
        try:
            size = path.stat().st_size
            entry = {"path": path.relative_to(root).as_posix(), "bytes": size, "sha256": sha256(path)}
            if size <= MAX_DOC_BYTES:
                content = path.read_text(encoding="utf-8-sig", errors="replace")
                entry["headings"] = [line.strip("# ").strip() for line in content.splitlines() if line.startswith("#")][:20]
                entry["text"] = content
            else:
                entry["warning"] = "Document exceeds automatic context limit; read selectively."
            docs.append(entry)
        except OSError as exc:
            docs.append({"path": path.relative_to(root).as_posix(), "error": str(exc)})
    return docs

def write_json(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

def active_project_config():
    path = TOOL_DIR / "project.json"
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def workspace_root():
    """Return the isolated workspace selected by the root-level active project pointer."""
    config = active_project_config()
    raw = config.get("workspace_dir")
    if not raw:
        return TOOL_DIR
    raw_path = Path(raw).expanduser()
    if raw_path.is_symlink():
        raise SystemExit("Configured project workspace cannot be a symbolic link.")
    candidate = raw_path.resolve()
    workspaces = (TOOL_DIR / "workspaces").resolve()
    if candidate.parent != workspaces:
        raise SystemExit("Configured workspace path is outside the managed workspaces directory.")
    return candidate


def project_workspace_for(folder_name):
    root = (TOOL_DIR / "workspaces").resolve()
    raw_candidate = root / folder_name
    if raw_candidate.is_symlink():
        raise SystemExit("Project workspace already exists as a symbolic link; refusing to use it.")
    candidate = raw_candidate.resolve()
    if candidate.parent != root:
        raise SystemExit("Unsafe project workspace name.")
    return candidate


def ensure_workspace(root=None):
    active_root = Path(root).resolve() if root else workspace_root()
    for name in WORKSPACE_DIRS:
        (active_root / name).mkdir(parents=True, exist_ok=True)
    (active_root / "output" / "pages").mkdir(parents=True, exist_ok=True)
    return active_root

def resolve_site_root(folder_name, sites_root):
    """Resolve a simple site-folder name beneath an explicitly selected sites root."""
    if not isinstance(folder_name, str) or not folder_name.strip():
        raise SystemExit("Site folder name is required, e.g. brandx")
    candidate_name = folder_name.strip()
    if Path(candidate_name).name != candidate_name or candidate_name in {".", ".."} or "/" in candidate_name or "\\" in candidate_name:
        raise SystemExit("Use a folder name only, not a path. Example: brandx")
    root = (Path(sites_root).expanduser().resolve() / candidate_name).resolve()
    parent = Path(sites_root).expanduser().resolve()
    if root.parent != parent:
        raise SystemExit("Site folder must be a direct child of the sites root.")
    if not root.is_dir():
        raise SystemExit(f"Site folder does not exist: {root}")
    return root


def select_site(args):
    sites_root = Path(args.sites_root).expanduser().resolve() if args.sites_root else repository_root().resolve()
    site_root = resolve_site_root(args.folder_name, sites_root)
    base_root = Path(args.base_site).expanduser().resolve() if args.base_site else default_base_site_root().resolve()
    docs_root, media_root = site_root / "docs-brand", site_root / "media"
    if not docs_root.is_dir():
        raise SystemExit(f"Brand documents folder not found: {docs_root}")
    project_workspace = project_workspace_for(args.folder_name.strip())
    config_path = TOOL_DIR / "project.json"
    config = active_project_config()
    config.update({
        "site_folder_name": args.folder_name.strip(),
        "site_root": str(site_root),
        "base_site_root": str(base_root),
        "brand_docs_relative": "docs-brand",
        "brand_media_relative": "media",
        "brand_media_root": str(media_root),
        "reference_dir": "references", "image_dir": "media", "output_dir": "output",
        "workspace_dir": str(project_workspace),
        "selected_at": datetime.now(timezone.utc).isoformat()
    })
    ensure_workspace(project_workspace)
    write_json(project_workspace / "project.json", config)
    write_json(config_path, config)
    print(f"Selected site: {args.folder_name.strip()}")
    print(f"Site root: {site_root}")
    print(f"Brand documents: {docs_root}")
    print(f"Brand images: {media_root} ({'found' if media_root.is_dir() else 'not created yet'})")
    print(f"Shared technical reference: {base_root}")
    print(f"Project workspace: {project_workspace}")
    print(f"Project config: {project_workspace / 'project.json'}")
    print(f"Active project pointer: {config_path}")
    print("Next: python html_tools.py prepare")


def init_workspace(args):
    root = ensure_workspace(TOOL_DIR)
    config = {
        "site_root": str(Path(args.site_root).expanduser().resolve()) if args.site_root else "",
        "base_site_root": str(Path(args.base_site).expanduser().resolve()) if args.base_site else str(default_base_site_root().resolve()),
        "brand_docs_relative": "docs-brand",
        "reference_dir": "references", "image_dir": "media", "output_dir": "output",
        "created_at": datetime.now(timezone.utc).isoformat()
    }
    write_json(TOOL_DIR / "project.json", config)
    print(f"Workspace ready: {root}")
    print(f"Project config: {TOOL_DIR / 'project.json'}")
    print("Add design references to references/; company images are read directly from the selected site media/ folder.")

def prepare(args):
    ensure_workspace()
    config_path = TOOL_DIR / "project.json"
    config = active_project_config()
    site_value = args.site_root or config.get("site_root")
    base_value = args.base_site or config.get("base_site_root") or str(default_base_site_root())
    if not site_value:
        raise SystemExit("Missing site folder. Run init with --site-root C:\\path\\to\\x")
    site_root, base_root = Path(site_value).expanduser().resolve(), Path(base_value).expanduser().resolve()
    docs_root, media_root, assets_root = site_root / "docs-brand", site_root / "media", base_root / "assets"
    if not site_root.is_dir():
        raise SystemExit(f"Site folder does not exist: {site_root}")
    if not assets_root.is_dir():
        raise SystemExit(f"Shared assets folder not found: {assets_root}")
    active_root = ensure_workspace()
    refs, out = active_root / "references", active_root / "output"
    brand_docs = read_brand_docs(docs_root)
    asset_files = inventory(assets_root)
    ref_files = inventory(refs)
    image_files = inventory(media_root, IMAGE_EXTENSIONS)
    from image_metadata import image_metadata
    for item in ref_files:
        if Path(item["path"]).suffix.lower() in IMAGE_EXTENSIONS:
            item["image_metadata"] = image_metadata(refs / item["path"])
    for item in image_files:
        item["image_metadata"] = image_metadata(media_root / item["path"])
    font_files = [x for x in asset_files if "/fonts/" in ("/" + x["path"].lower())]
    asset_names = {x["path"].lower() for x in asset_files}
    core = ["style.css", "rtl.css", "script.js", "page.css", "page.js", "site.css", "site.js", "typography.css", "content-renderer.css"]
    core_presence = {name: name in asset_names for name in core}
    manifest = {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "site_root": str(site_root), "brand_docs_root": str(docs_root), "brand_docs_found": docs_root.is_dir(),
        "brand_media_root": str(media_root), "brand_media_found": media_root.is_dir(),
        "shared_assets_root": str(assets_root),
        "policy": {"source_assets_are_read_only": True, "new_overrides_suffix": "-new",
                   "do_not_duplicate_existing_rules": True, "html_inline_css_js_forbidden_by_default": True},
        "counts": {"brand_documents": len(brand_docs), "reference_files": len(ref_files),
                   "company_images": len(image_files), "shared_asset_files": len(asset_files),
                   "font_and_icon_files": len(font_files)},
        "core_asset_presence": core_presence,
        "brand_documents": [{k:v for k,v in d.items() if k != "text"} for d in brand_docs],
        "references": ref_files, "company_images": image_files, "shared_assets": asset_files
    }
    write_json(out / "asset-map.json", manifest)
    write_json(out / "brand-docs-index.json", brand_docs)
    from brand_knowledge import build_brand_knowledge
    brand_knowledge = build_brand_knowledge(out)
    write_json(out / "references-index.json", ref_files)
    write_json(out / "images-index.json", image_files)
    lines = [
        "# Project preparation report", "",
        f"- Site folder: {site_root}", f"- Brand documents: {docs_root} ({len(brand_docs)} files)",
        f"- Shared assets: {assets_root} ({len(asset_files)} files)",
        f"- Visual references: {len(ref_files)} files", f"- Company images: {len(image_files)} files", "",
        "## Mandatory reuse rules",
        "- Treat shared assets as canonical; inspect before proposing replacements.",
        "- Never edit or overwrite original shared CSS, JS, fonts, or icon files.",
        "- Put only necessary additions in output files ending in -new.",
        "- Keep HTML free of inline style, script, and event-handler code.",
        "- Reuse public classes and section patterns; avoid per-button/per-section IDs or one-off classes without need.",
        "- Preserve the 1240px content-width system and responsive behavior unless explicitly justified.",
        "- Brand facts must come from this project's docs-brand, never from the base site.",
        "- Reference images guide design; company images are the source for this company's real identity and products.", "",
        "## Existing shared asset candidates"
    ]
    lines += [f"- {name}: {'found' if found else 'not found'}" for name, found in core_presence.items()]
    lines += ["", "## Brand documents"] + [f"- {d['path']}" for d in brand_docs]
    lines += ["", "## Visual references"] + [f"- {d['path']}" for d in ref_files]
    lines += ["", "## Company images"] + [f"- {d['path']}" for d in image_files]
    lines += ["", "Full inventories and extracted document text are in the adjacent JSON files."]
    (out / "PROJECT_CONTEXT.md").write_text("\n".join(lines) + "\n", encoding="utf-8")
    starters = {
        "style-new.css": "/* Project-specific additions only. Reuse shared style.css first. */\n",
        "rtl-new.css": "/* Project-specific RTL additions only. Reuse shared rtl.css first. */\n",
        "page-new.css": "/* New page/section rules only when shared page.css cannot cover the need. */\n",
        "script-new.js": "/* Project-specific behavior only. Reuse shared script.js first. */\n",
        "page-new.js": "/* Page-specific behavior only when shared page.js cannot cover the need. */\n"
    }
    for filename, content in starters.items():
        target = out / filename
        if not target.exists():
            target.write_text(content, encoding="utf-8")
    from html_intelligence import analyze
    intelligence = analyze(site_root, base_root, active_root)
    from visual_catalog import build_visual_catalog
    visual_catalog = build_visual_catalog(active_root, image_metadata, brand_images_root=media_root)
    from visual_profile import ensure_review_template, build_visual_profile
    review_path = out / "visual-review.json"
    ensure_review_template(out / "visual-input-index.json", review_path)
    visual_profile = build_visual_profile(
        review_path, out / "visual-profile.json", out / "VISUAL_TASTE_PROFILE.md"
    )
    print("Visual taste profile:")
    print(json.dumps({
        "annotated_references": visual_profile["reference_images_annotated"],
        "positive_examples": visual_profile["positive_examples_rating_4_or_5"],
        "evidence_level": visual_profile["confidence"],
        "review_file": str(review_path),
        "profile_report": str(out / "VISUAL_TASTE_PROFILE.md")
    }, ensure_ascii=False, indent=2))
    print("Visual review catalog:")
    print(json.dumps({
        "references": visual_catalog["reference_count"],
        "brand_images": visual_catalog["brand_image_count"],
        "gallery": str(out / "visual-catalog.html")
    }, ensure_ascii=False, indent=2))
    print("Brand knowledge review:")
    print(json.dumps({
        "candidate_count": brand_knowledge["knowledge"]["summary"]["candidate_count"],
        "potential_conflicts": brand_knowledge["knowledge"]["summary"]["conflict_count"],
        "report": brand_knowledge["markdown"]
    }, ensure_ascii=False, indent=2))
    print("CMS/code intelligence:")
    print(json.dumps(intelligence, ensure_ascii=False, indent=2))
    print(f"Preparation complete: {out}")
    print(json.dumps(manifest["counts"], ensure_ascii=False, indent=2))
    if not brand_docs:
        print("WARNING: no Markdown/TXT documents found in docs-brand.")
    if not image_files:
        print(f"NOTE: no company images found in {media_root}; add images to that site's media/ folder and prepare again.")



def brand_knowledge_command(args):
    ensure_workspace()
    config = active_project_config()
    site_value = config.get("site_root")
    if not site_value:
        raise SystemExit("No active site is configured. Run select-site or init first.")
    docs_root = Path(site_value).expanduser().resolve() / "docs-brand"
    if not docs_root.is_dir():
        raise SystemExit(f"Brand documents folder not found: {docs_root}")
    # Refresh the source index before rebuilding the knowledge ledger so this
    # command never silently reviews stale document text.
    write_json(workspace_root() / "output" / "brand-docs-index.json", read_brand_docs(docs_root))
    from brand_knowledge import build_brand_knowledge
    result = build_brand_knowledge(workspace_root() / "output")
    summary = result["knowledge"]["summary"]
    print(json.dumps({
        "json": result["json"], "markdown": result["markdown"],
        "status": result["knowledge"]["status"], **summary
    }, ensure_ascii=False, indent=2))


def review_brand_knowledge_command(args):
    active_root = ensure_workspace()
    config = active_project_config()
    site_value = config.get("site_root")
    if not site_value:
        raise SystemExit("No active site is configured. Run select-site or init first.")
    docs_root = Path(site_value).expanduser().resolve() / "docs-brand"
    if not docs_root.is_dir():
        raise SystemExit(f"Brand documents folder not found: {docs_root}")
    from brand_knowledge import build_brand_knowledge, review_brand_knowledge
    out = active_root / "output"
    # Refresh the source index and candidate ledger before accepting a decision.
    write_json(out / "brand-docs-index.json", read_brand_docs(docs_root))
    build_brand_knowledge(out)
    record = review_brand_knowledge(out, args.candidate_id, args.decision, args.reason)
    result = build_brand_knowledge(out)
    print(json.dumps({
        "review": record,
        "approved_candidate_count": result["knowledge"]["summary"]["approved_candidate_count"],
        "knowledge_file": result["json"],
        "review_ledger": str(out / "brand-knowledge-reviews.json"),
    }, ensure_ascii=False, indent=2))


def resolve_brand_conflict_command(args):
    active_root = ensure_workspace()
    config = active_project_config()
    site_value = config.get("site_root")
    if not site_value:
        raise SystemExit("No active site is configured. Run select-site or init first.")
    docs_root = Path(site_value).expanduser().resolve() / "docs-brand"
    if not docs_root.is_dir():
        raise SystemExit(f"Brand documents folder not found: {docs_root}")
    from brand_knowledge import build_brand_knowledge, resolve_brand_conflict
    out = active_root / "output"
    write_json(out / "brand-docs-index.json", read_brand_docs(docs_root))
    build_brand_knowledge(out)
    record = resolve_brand_conflict(out, args.conflict_id, args.decision, args.reason, args.selected_candidate)
    result = build_brand_knowledge(out)
    print(json.dumps({
        "resolution": record,
        "remaining_blocking_conflicts": sum(1 for item in result["knowledge"]["conflicts"] if item.get("blocking", True)),
        "knowledge_file": result["json"],
        "resolution_ledger": str(out / "brand-knowledge-conflict-resolutions.json"),
    }, ensure_ascii=False, indent=2))


def visual_profile_command(args):
    active_root = ensure_workspace()
    out = active_root / "output"
    index_path = out / "visual-input-index.json"
    if not index_path.exists():
        raise SystemExit("Visual catalog not found. Run prepare first.")
    from visual_profile import ensure_review_template, build_visual_profile
    review_path = out / "visual-review.json"
    ensure_review_template(index_path, review_path)
    profile = build_visual_profile(review_path, out / "visual-profile.json", out / "VISUAL_TASTE_PROFILE.md")
    print(json.dumps({
        "annotated_references": profile["reference_images_annotated"],
        "positive_examples": profile["positive_examples_rating_4_or_5"],
        "evidence_level": profile["confidence"],
        "report": str(out / "VISUAL_TASTE_PROFILE.md")
    }, ensure_ascii=False, indent=2))

def page_asset_files():
    out = workspace_root() / "output"
    return {
        "style-new.css": ("/* {name} */", "/* END {name} */"),
        "rtl-new.css": ("/* {name} */", "/* END {name} */"),
        "page-new.css": ("/* {name} */", "/* END {name} */"),
        "script-new.js": ("// {name}", "// END {name}"),
        "page-new.js": ("// {name}", "// END {name}")
    }

def validate_page_name(value):
    name = Path(value).name
    if name != value or not name.lower().endswith(".html") or name in {"", ".", ".."}:
        raise SystemExit("Page name must be a simple HTML filename, e.g. 1.html")
    return name

def add_page(args):
    active_root = ensure_workspace()
    name = validate_page_name(args.name)
    page_path = workspace_root() / "output" / "pages" / name
    if page_path.exists():
        raise SystemExit(f"Page already exists; refusing to overwrite: {page_path}")
    for filename, markers in page_asset_files().items():
        target = workspace_root() / "output" / filename
        if not target.exists():
            target.write_text("", encoding="utf-8")
        content = target.read_text(encoding="utf-8")
        start, end = (part.format(name=name) for part in markers)
        if start in content or end in content:
            raise SystemExit(f"Page section marker already exists or is incomplete in {filename}")
    page_path.write_text(
        '<!doctype html>\n<html lang="fa" dir="rtl">\n'
        '<head>\n  <meta charset="utf-8">\n'
        '  <meta name="viewport" content="width=device-width, initial-scale=1">\n'
        '  <title></title>\n</head>\n<body>\n</body>\n</html>\n',
        encoding="utf-8"
    )
    for filename, markers in page_asset_files().items():
        target = workspace_root() / "output" / filename
        start, end = (part.format(name=name) for part in markers)
        content = target.read_text(encoding="utf-8")
        section = f"{start}\n{end}\n"
        target.write_text(content.rstrip() + ("\n\n" if content.strip() else "") + section, encoding="utf-8")
    print(f"Created {page_path}")
    print(f"Registered isolated CSS/JS sections for {name} in all *-new asset files.")

def remove_page_sections(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    import re
    removed = []
    for filename, markers in page_asset_files().items():
        target = workspace_root() / "output" / filename
        if not target.exists():
            continue
        start, end = (part.format(name=name) for part in markers)
        content = target.read_text(encoding="utf-8")
        pattern = re.compile(r"(?m)^" + re.escape(start) + r"\r?\n.*?^" + re.escape(end) + r"\r?\n?", re.S)
        updated, count = pattern.subn("", content)
        if count:
            target.write_text(updated.lstrip("\r\n"), encoding="utf-8")
            removed.append(filename)
    page_path = workspace_root() / "output" / "pages" / name
    if args.delete_html and page_path.exists():
        page_path.unlink()
        print(f"Deleted HTML file: {page_path}")
    print(f"Removed sections for {name} from: {', '.join(removed) if removed else 'no files'}")
    if not args.delete_html and page_path.exists():
        print("HTML file was kept. Pass --delete-html only if you also want it deleted.")

def design_brief_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from design_brief import build_design_brief
    result = build_design_brief(workspace_root() / "output", name, args.goal or "", args.audience or "", args.action or "")
    print(json.dumps({"json": result["json"], "markdown": result["markdown"], "readiness": result["brief"]["readiness"]}, ensure_ascii=False, indent=2))

def page_architecture_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from page_architecture import build_page_architecture
    result = build_page_architecture(workspace_root() / "output", name, args.goal or "", args.audience or "", args.action or "")
    print(json.dumps({"json": result["json"], "markdown": result["markdown"], "status": result["plan"]["status"], "readiness": result["plan"]["readiness"]}, ensure_ascii=False, indent=2))

def content_blueprint_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from content_blueprint import build_content_blueprint
    result = build_content_blueprint(workspace_root() / "output", name)
    print(json.dumps({"json": result["json"], "markdown": result["markdown"], "status": result["blueprint"]["status"], "sections": len(result["blueprint"]["sections"]), "readiness": result["blueprint"]["readiness"]}, ensure_ascii=False, indent=2))

def writing_packet_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from writing_packet import build_writing_packet
    result = build_writing_packet(workspace_root() / "output", name, args.language or "fa", args.tone or "")
    print(json.dumps({"json": result["json"], "markdown": result["markdown"], "status": result["packet"]["status"], "sections": len(result["packet"]["sections"]), "approval": result["packet"]["approval"]}, ensure_ascii=False, indent=2))

def quality_review_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from quality_review import review_copy
    result = review_copy(workspace_root() / "output", name, args.draft or None)
    print(json.dumps({"json": result["json"], "markdown": result["markdown"], "summary": result["review"]["summary"], "status": result["review"]["status"], "approval": result["review"]["approval"]}, ensure_ascii=False, indent=2))

def layout_audit_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    config_path = TOOL_DIR / "project.json"
    config = json.loads(config_path.read_text(encoding="utf-8")) if config_path.exists() else {}
    html_path = Path(args.html).expanduser().resolve() if args.html else workspace_root() / "output" / "pages" / name
    css_paths = [Path(x).expanduser().resolve() for x in (args.css or [])]
    if not css_paths:
        base = Path(config.get("base_site_root") or default_base_site_root()).expanduser().resolve()
        css_paths = [base / "assets" / x for x in ("style.css", "rtl.css", "page.css")]
        css_paths = [x for x in css_paths if x.is_file()]
    from layout_audit import audit_layout
    result = audit_layout(html_path, css_paths, workspace_root() / "output" / "pages", name)
    print(json.dumps({"json": result.get("json_path"), "markdown": result.get("markdown_path"), "sections": len(result["sections"]), "status": result["status"], "approval": result["approval"]}, ensure_ascii=False, indent=2))

def browser_audit_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    target = args.target or str(workspace_root() / "output" / "pages" / name)
    from browser_audit import run_browser_audit
    result = run_browser_audit(target, workspace_root() / "output" / "pages", name, args.executable, args.timeout)
    print(json.dumps({"json": result["json_path"], "markdown": result["markdown_path"], "summary": result["summary"], "status": result["status"], "approval": result["approval"]}, ensure_ascii=False, indent=2))

def browser_fix_draft_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    audit = Path(args.audit).expanduser().resolve() if args.audit else workspace_root() / "output" / "pages" / f"{Path(name).stem}.browser-audit.json"
    from browser_fix_draft import build_browser_fix_draft
    result = build_browser_fix_draft(audit, name, workspace_root() / "output", args.output_dir)
    print(json.dumps({
        "json": result["json_path"], "markdown": result["markdown_path"],
        "findings": result["finding_count"], "status": result["status"],
        "source_files_modified": False, "approval_required": True
    }, ensure_ascii=False, indent=2))


def visual_compare_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from visual_comparison import build_visual_comparison
    result = build_visual_comparison(workspace_root() / "output", name, args.audit)
    print(json.dumps({"gallery": result["gallery"], "prompt": result["prompt"], "positive_references": result["positive_reference_count"], "captures": len(result["captures"]), "status": result["status"], "approval": result["approval"]}, ensure_ascii=False, indent=2))

def change_plan_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from change_control import build_change_plan
    target = args.plan or (workspace_root() / "output" / "pages" / f"{Path(name).stem}.change-plan.json")
    result = build_change_plan(workspace_root() / "output", name, args.changes, target)
    print(json.dumps({"plan": result["plan_path"], "diff": result["diff_path"], "status": result["plan"]["status"], "ready_changes": sum(x["status"] == "ready" for x in result["plan"]["changes"]), "rejected_changes": sum(x["status"] != "ready" for x in result["plan"]["changes"]), "approval_required": True}, ensure_ascii=False, indent=2))

def change_apply_command(args):
    ensure_workspace()
    from change_control import apply_change_plan
    result = apply_change_plan(workspace_root() / "output", args.plan, args.approve)
    print(json.dumps(result, ensure_ascii=False, indent=2))

def change_rollback_command(args):
    ensure_workspace()
    from change_control import rollback_change_plan
    result = rollback_change_plan(workspace_root() / "output", args.plan)
    print(json.dumps(result, ensure_ascii=False, indent=2))

def validation_audit_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    config_path = TOOL_DIR / "project.json"
    config = json.loads(config_path.read_text(encoding="utf-8")) if config_path.exists() else {}
    html_path = Path(args.html).expanduser().resolve() if args.html else workspace_root() / "output" / "pages" / name
    css_paths = [Path(x).expanduser().resolve() for x in (args.css or [])]
    if not css_paths:
        base = Path(config.get("base_site_root") or default_base_site_root()).expanduser().resolve()
        css_paths = [workspace_root() / "output" / x for x in ("style-new.css", "rtl-new.css", "page-new.css")]
        css_paths += [base / "assets" / x for x in ("style.css", "rtl.css", "page.css")]
        css_paths = [x for x in css_paths if x.is_file()]
    from validation_audit import audit_page
    result = audit_page(html_path, css_paths, workspace_root() / "output" / "pages", name)
    print(json.dumps({"json": result.get("json_path"), "markdown": result.get("markdown_path"), "summary": result["summary"], "approval": result["approval"]}, ensure_ascii=False, indent=2))

def compose_layout_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from layout_composer import write_composition_report
    visual_profile = Path(args.visual_profile).expanduser().resolve() if args.visual_profile else workspace_root() / "output" / "visual-profile.json"
    result = write_composition_report(args.spec, name, workspace_root() / "output" / "pages", visual_profile)
    print(json.dumps(result, ensure_ascii=False, indent=2))

def layout_concepts_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from layout_concepts import write_concepts
    result = write_concepts(args.spec, name, workspace_root() / "output" / "pages")
    print(json.dumps(result, ensure_ascii=False, indent=2))

def layout_previews_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    config_path = TOOL_DIR / "project.json"
    config = json.loads(config_path.read_text(encoding="utf-8")) if config_path.exists() else {}
    site_root = args.site_root or config.get("site_root", "")
    from layout_previews import build_layout_previews
    result = build_layout_previews(args.report, workspace_root() / "output" / "previews",
                                   site_root=site_root, overwrite=args.overwrite, expected_page=name)
    print(json.dumps(result, ensure_ascii=False, indent=2))

def layout_evolve_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from layout_evolution import compose_evolved_layout
    result = compose_evolved_layout(args.source, args.report, args.feedback,
                                    workspace_root() / "output" / "pages" / f"{Path(name).stem}.layout-evolution",
                                    expected_page=name)
    print(json.dumps({"evolved_spec": result["evolved_spec"],
                      "report": str(workspace_root() / "output" / "pages" / f"{Path(name).stem}.layout-evolution" / f"{Path(name).stem}.layout-evolution.json"),
                      "status": result["status"], "changes": sum(1 for x in result["changes"] if x["changed"]),
                      "production_generation_authorized": result["approval"]["production_generation_authorized"]},
                     ensure_ascii=False, indent=2))

def layout_scorecard_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from layout_scorecard import compare_layout_previews
    result = compare_layout_previews(args.manifest, workspace_root() / "output" / "pages",
                                    evidence_path=args.evidence, expected_page=name)
    print(json.dumps({"json": result["json_path"], "markdown": result["markdown_path"],
                      "status": result["status"], "concepts": len(result["concepts"]),
                      "automatic_winner": result["selection_policy"]["automatic_winner"],
                      "approval": result["approval"]}, ensure_ascii=False, indent=2))

def build_page_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    config_path = TOOL_DIR / "project.json"
    config = json.loads(config_path.read_text(encoding="utf-8")) if config_path.exists() else {}
    site_root = args.site_root or config.get("site_root", "")
    from page_builder import build_page
    if not args.approval:
        raise SystemExit("HTML generation requires a hash-bound human approval record. Run prepare-build-approval after quality-review.")
    result = build_page(workspace_root() / "output", name, args.spec, site_root,
                        approval_path=args.approval)
    print(json.dumps(result, ensure_ascii=False, indent=2))

def prepare_build_approval_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    from build_authorization import create_approval_template
    config = active_project_config()
    site_root = config.get("site_root", "")
    result = create_approval_template(workspace_root() / "output", name, args.spec, args.output, site_root)
    print(json.dumps(result, ensure_ascii=False, indent=2))


def release_gate_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    stem = Path(name).stem
    pages = workspace_root() / "output" / "pages"
    report_paths = {
        "validation": Path(args.validation).expanduser().resolve() if args.validation else pages / f"{stem}.validation-audit.json",
        "accessibility": Path(args.accessibility).expanduser().resolve() if args.accessibility else pages / f"{stem}.accessibility-audit.json",
        "browser": Path(args.browser).expanduser().resolve() if args.browser else pages / f"{stem}.browser-audit.json",
        "scenario": Path(args.scenario).expanduser().resolve() if args.scenario else pages / f"{stem}.scenario-run.json",
    }
    approvals = Path(args.approvals).expanduser().resolve()
    from release_gate import evaluate_release
    result = evaluate_release(name, report_paths, approvals, pages)
    print(json.dumps({"status": result["status"], "summary": result["summary"],
        "json": result.get("json_path"), "markdown": result.get("markdown_path"),
        "approval": result["approval"]}, ensure_ascii=False, indent=2))

def scenario_run_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    target = args.target or str(workspace_root() / "output" / "pages" / name)
    from scenario_runner import run_scenarios
    result = run_scenarios(target, args.scenario, workspace_root() / "output" / "pages", name, args.timeout)
    print(json.dumps({"status": result["status"], "summary": result["summary"], "json": result.get("json_path"), "markdown": result.get("markdown_path"), "approval": result["approval"]}, ensure_ascii=False, indent=2))

def interaction_audit_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    target = args.target or str(workspace_root() / "output" / "pages" / name)
    from interaction_audit import audit_interactions
    result = audit_interactions(target, workspace_root() / "output" / "pages", name, args.timeout)
    print(json.dumps({"json": result.get("json_path"), "markdown": result.get("markdown_path"), "summary": result["summary"], "approval": result["approval"]}, ensure_ascii=False, indent=2))

def accessibility_audit_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    html_path = Path(args.html).expanduser().resolve() if args.html else workspace_root() / "output" / "pages" / name
    from accessibility_audit import audit_accessibility
    result = audit_accessibility(html_path, workspace_root() / "output" / "pages", name)
    print(json.dumps({"json": result.get("json_path"), "markdown": result.get("markdown_path"), "summary": result["summary"], "approval": result["approval"]}, ensure_ascii=False, indent=2))

def browser_compare_command(args):
    ensure_workspace()
    name = validate_page_name(args.name)
    before = Path(args.before).expanduser().resolve() if args.before else workspace_root() / "output" / "pages" / f"{Path(name).stem}.browser-audit.before.json"
    after = Path(args.after).expanduser().resolve() if args.after else workspace_root() / "output" / "pages" / f"{Path(name).stem}.browser-audit.json"
    from browser_regression import compare_browser_audits
    result = compare_browser_audits(before, after, workspace_root() / "output" / "pages", name)
    print(json.dumps({"json": result.get("json_path"), "markdown": result.get("markdown_path"), "gallery": result.get("gallery_path"), "summary": result["summary"], "approval": result["approval"]}, ensure_ascii=False, indent=2))
def main():
    parser = argparse.ArgumentParser(description="Prepare a reusable, brand-aware HTML production workspace.")
    sub = parser.add_subparsers(dest="command", required=True)
    p = sub.add_parser("init", help="Create references/images/output workspace.")
    p.add_argument("--site-root", help="New site folder containing docs-brand.")
    p.add_argument("--base-site", help="Base site folder containing assets/.")
    p.set_defaults(func=init_workspace)
    p = sub.add_parser("select-site", help="Select a site by folder name; docs-brand and media are resolved automatically.")
    p.add_argument("folder_name", help="Site folder name only, e.g. brandx.")
    p.add_argument("--sites-root", help="Parent directory containing site folders; defaults to the directory containing akampack/.")
    p.add_argument("--base-site", help="Technical reference site; defaults to the bundled AkamPack site folder.")
    p.set_defaults(func=select_site)
    p = sub.add_parser("prepare", help="Inventory selected site's docs-brand/media, references, and shared assets.")
    p.add_argument("--site-root", help="Override configured new-site folder.")
    p.add_argument("--base-site", help="Override configured base-site folder.")
    p.set_defaults(func=prepare)
    p = sub.add_parser("visual-profile", help="Rebuild visual taste profile from your explicit image reviews.")
    p.set_defaults(func=visual_profile_command)
    p = sub.add_parser("design-brief", help="Compile a traceable page-specific creative brief.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--goal", help="Page goal.")
    p.add_argument("--audience", help="Primary audience.")
    p.add_argument("--action", help="Primary conversion action.")
    p.set_defaults(func=design_brief_command)
    p = sub.add_parser("page-architecture", help="Propose reviewable page structure and evidence-based image candidates.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--goal", help="Override page goal.")
    p.add_argument("--audience", help="Override primary audience.")
    p.add_argument("--action", help="Override primary conversion action.")
    p.set_defaults(func=page_architecture_command)
    p = sub.add_parser("brand-knowledge", help="Extract source-traced brand fact candidates and flag possible numeric conflicts.")
    p.set_defaults(func=brand_knowledge_command)
    p = sub.add_parser("review-knowledge", help="Approve or reject a source-hash-bound brand fact candidate.")
    p.add_argument("candidate_id", help="Candidate ID from brand-knowledge.json, e.g. F0001.")
    p.add_argument("decision", choices=("approved", "rejected"))
    p.add_argument("--reason", required=True, help="Human review rationale (at least 12 characters).")
    p.set_defaults(func=review_brand_knowledge_command)
    p = sub.add_parser("resolve-brand-conflict", help="Resolve a potential numeric conflict with a source-bound human decision.")
    p.add_argument("conflict_id", help="Conflict ID from brand-knowledge.json, e.g. C0001.")
    p.add_argument("decision", choices=("distinguish", "prefer_first", "prefer_second", "neither_verified"))
    p.add_argument("--reason", required=True, help="Explain the evidence or scope distinction (at least 20 characters).")
    p.add_argument("--selected-candidate", help="Optional explicit candidate ID for prefer_first/prefer_second.")
    p.set_defaults(func=resolve_brand_conflict_command)
    p = sub.add_parser("content-blueprint", help="Collect traceable brand-source excerpts for each page section.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.set_defaults(func=content_blueprint_command)
    p = sub.add_parser("writing-packet", help="Compile source-bounded writing instructions and claim ledger schema.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--language", default="fa", help="Content language code.")
    p.add_argument("--tone", help="Tone only when supported by approved brand guidance.")
    p.set_defaults(func=writing_packet_command)
    p = sub.add_parser("quality-review", help="Run heuristic source, repetition, generic-copy and length checks on a returned draft JSON.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--draft", help="Optional path to writer-returned JSON; defaults to output/pages/<page>.draft.json.")
    p.set_defaults(func=quality_review_command)
    p = sub.add_parser("layout-audit", help="Inspect a page HTML and selected CSS files for static layout signals.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--html", help="HTML source path; defaults to output/pages/<name>.")
    p.add_argument("--css", action="append", help="CSS source path; repeat for multiple files. Defaults to base-site style.css, rtl.css and page.css.")
    p.set_defaults(func=layout_audit_command)
    p = sub.add_parser("browser-audit", help="Capture real Chromium screenshots and responsive DOM diagnostics at desktop, tablet and mobile sizes.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--target", help="HTTP(S) URL or local HTML file; defaults to output/pages/<name>.")
    p.add_argument("--executable", help="Optional Chromium executable path.")
    p.add_argument("--timeout", type=int, default=30000, help="Navigation timeout in milliseconds.")
    p.set_defaults(func=browser_audit_command)
    p = sub.add_parser("browser-fix-draft", help="Create a human-reviewable CSS correction brief from browser-audit evidence; never writes patches.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--audit", help="Browser-audit JSON; defaults to output/pages/<page>.browser-audit.json.")
    p.add_argument("--output-dir", help="Optional report directory; defaults to output/pages.")
    p.set_defaults(func=browser_fix_draft_command)
    p = sub.add_parser("visual-compare", help="Assemble browser captures and positively reviewed references into a multimodal comparison packet.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--audit", help="Optional browser-audit JSON path.")

    p.set_defaults(func=visual_compare_command)
    p = sub.add_parser("change-plan", help="Validate proposed page changes and create a reviewable unified diff; does not modify source files.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--changes", required=True, help="JSON change specification.")
    p.add_argument("--plan", help="Output plan path; defaults to output/pages/<page>.change-plan.json.")
    p.set_defaults(func=change_plan_command)
    p = sub.add_parser("change-apply", help="Apply a fully validated change plan; requires explicit --approve.")
    p.add_argument("--plan", required=True, help="Change plan JSON path.")
    p.add_argument("--approve", action="store_true", help="Explicitly approve applying the staged changes.")
    p.set_defaults(func=change_apply_command)
    p = sub.add_parser("change-rollback", help="Restore files from the verified backups of an applied change plan.")
    p.add_argument("--plan", required=True, help="Applied change plan JSON path.")
    p.set_defaults(func=change_rollback_command)
    p = sub.add_parser("compose-layout", help="Recommend a non-destructive visual composition for a structured page spec.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--spec", required=True, help="Structured page specification JSON.")
    p.add_argument("--visual-profile", help="Reviewed visual-profile JSON; defaults to output/visual-profile.json.")
    p.set_defaults(func=compose_layout_command)
    p = sub.add_parser("layout-concepts", help="Generate three alternative, non-destructive page-spec concepts.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--spec", required=True, help="Source page specification JSON.")
    p.set_defaults(func=layout_concepts_command)
    p = sub.add_parser("layout-previews", help="Build isolated browser previews for the three layout concepts.")
    p.add_argument("name", help="Target HTML filename matching the concepts report.")
    p.add_argument("--report", required=True, help="JSON report produced by layout-concepts.")
    p.add_argument("--site-root", help="Override configured site root for docs-brand claim-source checks.")
    p.add_argument("--overwrite", action="store_true", help="Replace this page's existing isolated preview directory.")
    p.set_defaults(func=layout_previews_command)
    p = sub.add_parser("layout-evolve", help="Combine human-selected visual variants from the three concepts into a new isolated spec.")
    p.add_argument("name", help="Target HTML filename matching the concept report.")
    p.add_argument("--source", required=True, help="Original approved page spec JSON.")
    p.add_argument("--report", required=True, help="Report generated by layout-concepts.")
    p.add_argument("--feedback", required=True, help="Human-authored section_choices JSON.")
    p.set_defaults(func=layout_evolve_command)
    p = sub.add_parser("layout-scorecard", help="Compare measurable structure, content, CSS, browser and accessibility evidence for three concepts.")
    p.add_argument("name", help="Target HTML filename matching the preview manifest.")
    p.add_argument("--manifest", required=True, help="preview-manifest.json from layout-previews.")
    p.add_argument("--evidence", help="Optional JSON mapping concept IDs to browser_audit and accessibility_audit report paths.")
    p.set_defaults(func=layout_scorecard_command)
    p = sub.add_parser("prepare-build-approval", help="Create a hash-bound, unapproved human review template for one exact spec and quality report.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--spec", required=True, help="Exact structured page specification JSON to review.")
    p.add_argument("--output", help="Optional approval-template output path.")
    p.set_defaults(func=prepare_build_approval_command)
    p = sub.add_parser("build-page", help="Compile HTML only after hash-bound human approval of the spec and quality report.")
    p.add_argument("name", help="Target HTML filename; create its skeleton first with add-page.")
    p.add_argument("--spec", required=True, help="Structured page specification JSON.")
    p.add_argument("--approval", required=True, help="Human approval JSON created by prepare-build-approval and explicitly completed.")
    p.add_argument("--site-root", help="Override configured new-site root for docs-brand claim-source checks.")
    p.set_defaults(func=build_page_command)
    p = sub.add_parser("release-gate", help="Aggregate audits and human approvals into a conservative release-readiness report.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--validation", help="Static validation JSON; defaults to output/pages/<name>.validation-audit.json.")
    p.add_argument("--accessibility", help="Accessibility JSON; defaults to output/pages/<name>.accessibility-audit.json.")
    p.add_argument("--browser", help="Browser audit JSON; defaults to output/pages/<name>.browser-audit.json.")
    p.add_argument("--scenario", help="Scenario matrix JSON; defaults to output/pages/<name>.scenario-run.json.")
    p.add_argument("--approvals", required=True, help="Separate human-reviewed approvals JSON.")
    p.set_defaults(func=release_gate_command)
    p = sub.add_parser("scenario-run", help="Run an explicitly authored, allow-listed browser interaction scenario.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--scenario", required=True, help="JSON file containing explicit scenario steps.")
    p.add_argument("--target", help="HTTP(S) URL or local HTML file; defaults to output/pages/<name>.")
    p.add_argument("--timeout", type=int, default=8000, help="Per-step timeout in milliseconds.")
    p.set_defaults(func=scenario_run_command)
    p = sub.add_parser("interaction-audit", help="Observe links, controls, forms and keyboard focus in Chromium without submitting or activating actions.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--target", help="HTTP(S) URL or local HTML file; defaults to output/pages/<name>.")
    p.add_argument("--timeout", type=int, default=30000, help="Navigation timeout in milliseconds.")
    p.set_defaults(func=interaction_audit_command)
    p = sub.add_parser("accessibility-audit", help="Run conservative static accessibility checks on HTML.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--html", help="HTML source path; defaults to output/pages/<name>.")
    p.set_defaults(func=accessibility_audit_command)
    p = sub.add_parser("browser-compare", help="Compare before/after Chromium audits for measurable regressions.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--before", required=True, help="Earlier browser-audit JSON report.")
    p.add_argument("--after", required=True, help="New browser-audit JSON report.")
    p.set_defaults(func=browser_compare_command)
    p = sub.add_parser("validation-audit", help="Run static HTML, local-reference and conservative CSS conflict checks.")
    p.add_argument("name", help="Target HTML filename, e.g. about.html")
    p.add_argument("--html", help="HTML source path; defaults to output/pages/<name>.")
    p.add_argument("--css", action="append", help="CSS path; repeat for multiple files. Defaults to page overrides and base styles.")
    p.set_defaults(func=validation_audit_command)
    p = sub.add_parser("add-page", help="Create an HTML file and isolated CSS/JS sections.")
    p.add_argument("name", help="HTML filename, e.g. 1.html")
    p.set_defaults(func=add_page)
    p = sub.add_parser("remove-page-sections", help="Remove only the CSS/JS sections belonging to an HTML file.")
    p.add_argument("name", help="HTML filename, e.g. 1.html")
    p.add_argument("--delete-html", action="store_true", help="Also delete the corresponding HTML file.")
    p.set_defaults(func=remove_page_sections)
    args = parser.parse_args()
    migrate_legacy_workspace()
    args.func(args)

if __name__ == "__main__":
    main()
