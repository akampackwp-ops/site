#!/usr/bin/env python3
"""Conservative CSS token and selector-consumer audit for AkamPack shared styles."""
from __future__ import annotations

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CSS_FILES = (ROOT / "theme/css/mother.css", ROOT / "theme/css/rtl.css")
JS_FILES = tuple((ROOT / "theme/js").glob("*.js"))
HTML_FILES = tuple((ROOT / "theme").glob("*.html"))


def main() -> int:
    css = "\n".join(path.read_text(encoding="utf-8") for path in CSS_FILES)
    consumers = "\n".join(
        path.read_text(encoding="utf-8") for path in (*HTML_FILES, *JS_FILES)
    )
    declarations = dict(re.findall(r"(--[a-zA-Z0-9_-]+)\\s*:\\s*([^;{}]+)", css))
    references = set(re.findall(r"var\\(\\s*(--[a-zA-Z0-9_-]+)", css))
    unused_tokens = sorted(name for name in declarations if name not in references)

    selector_candidates: set[str] = set()
    for match in re.finditer(r"([^{}]+)\\{", css):
        selector_group = match.group(1).strip()
        if selector_group.startswith("@") or selector_group.startswith("/*"):
            continue
        for selector in selector_group.split(","):
            selector = selector.strip()
            if not selector or selector.startswith("@"):
                continue
            classes = re.findall(r"\\.([a-zA-Z_][\\w-]*)", selector)
            ids = re.findall(r"#([a-zA-Z_][\\w-]*)", selector)
            for name in classes:
                if not re.search(r"class\\s*=\\s*['\"][^'\"]*(?:^|\\s)" + re.escape(name) + r"(?:\\s|$)", consumers):
                    # Include a broader token check to catch class names assembled in JS.
                    if not re.search(r"['\"]" + re.escape(name) + r"['\"]", consumers):
                        selector_candidates.add("." + name)
            for name in ids:
                if not re.search(r"id\\s*=\\s*['\"]" + re.escape(name) + r"['\"]", consumers):
                    selector_candidates.add("#" + name)

    report = {
        "cssFiles": [str(path.relative_to(ROOT)) for path in CSS_FILES],
        "htmlConsumersScanned": len(HTML_FILES),
        "javascriptConsumersScanned": len(JS_FILES),
        "declaredTokens": len(declarations),
        "tokensWithoutVarReferences": unused_tokens,
        "unreferencedSelectorCandidates": sorted(selector_candidates),
        "deletionPolicy": "Candidates are advisory only; no CSS is deleted without manual review of legacy, generated, and runtime consumers.",
    }
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
