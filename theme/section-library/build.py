from pathlib import Path
import re

ROOT = Path(__file__).resolve().parent
SOURCE = ROOT / "page.source.html"
SECTIONS = ROOT / "sections"
OUTPUT = ROOT / "preview.html"
PATTERN = re.compile(r"<!-- @section: ([a-z0-9-]+) -->")

def render(match):
    section_id = match.group(1)
    section_file = SECTIONS / f"{section_id}.html"
    if not section_file.is_file() or section_file.parent != SECTIONS:
        raise SystemExit(f"Unknown section: {section_id}")
    return section_file.read_text(encoding="utf-8").strip()

source = SOURCE.read_text(encoding="utf-8")
result, count = PATTERN.subn(render, source)
if count == 0:
    raise SystemExit("No section markers found.")
if "<!-- @section:" in result:
    raise SystemExit("An unresolved section marker remains.")
OUTPUT.write_text(result + "\n", encoding="utf-8")
print(f"Built {OUTPUT.name}: {count} sections")
