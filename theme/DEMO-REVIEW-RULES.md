# AkamPack demo review and asset rules

## Review workflow
- All demo pages in this folder use the shared `section-review.js` and `section-review.css` tools.
- In review mode, every `section`, navigation menu (`nav`), and footer has a temporary delete control and a small note icon.
- Deleting hides the target only; it does not alter the original HTML. No delete action means the target is approved.
- Notes are saved per demo and per target in browser local storage.
- Use the review panel's save button to choose the local `theme/` folder and write the cumulative report as `DEMO-REVIEW-REPORT.json` directly there (no download). The browser asks for folder access; after saving, commit and push that JSON file in GitHub Desktop so it becomes available in the repository.
- When interpreting a report, treat repeated deletions as negative layout/section preferences and notes as explicit corrections or design guidance. Preserve all non-deleted targets as approved unless a note says otherwise.
- Apply the accumulated preferences and corrections to every newly created demo or final website page.

## Shared image filename conventions
All image paths below are relative to each demo HTML file and point into `theme/img/`.

- General photography and product/application images: `img/1.jpg`, `img/2.jpg`, `img/3.jpg` ... in visual order from top to bottom.
- Customer/partner brand logos use PNG files with stable brand identities:
  - `b1.png` — Kaleh
  - `b2.png` — Alis
  - `b3.png` — Zamzam
  - `b4.png` — SAIPA
  - `b5.png` — Damavand
  - `b6.png` — Behnoush
  - `b7.png` — Nestlé Waters
  - `b8.png` — Darou
- Export country flags use PNG files with stable country identities:
  - `k1.png` — Iraq
  - `k2.png` — Afghanistan
  - `k3.png` — Russia
  - `k4.png` — Georgia
  - `k5.png` — Armenia
  - `k6.png` — Turkmenistan
  - `k7.png` — Turkey
- Award/trophy/plaque images use `t1.jpg`, `t2.jpg`, `t3.jpg` ... in their visual order. Any HTML section that displays an actual trophy/plaque must reference these `img/tN.jpg` names, never the general sequential photo names.
- Never reuse the sequential general-photo filenames for brand logos, country flags, or trophies.
- Reuse the same semantic filename for the same brand/country across every demo; do not renumber based on the order in which logos or countries happen to appear.

## Preferences learned from the first user review (2026-11-14)

These are explicit preferences extracted from the review reports for demos 2, 3, and 4. Apply them to future demos and revisions:

- Persian typography must be polished and visually strong. Do not mechanically replace attractive Latin typography with a weak Persian treatment; redesign the Persian hierarchy, spacing, line-height, weight, and proportions with equal care.
- Prefer a high-quality Persian font with a slightly heavier/bolder appearance for navigation and key interface text. The user specifically found the Persian menu font too weak compared with the original Latin menu.
- Carefully proofread every page and remove all leftover Latin/English words from visible Persian copy, including mixed-language sentences, product labels, section copy, and contact text. Do not leave accidental bilingual fragments.
- Avoid black/dark gradients, especially heavy dark overlays on hero imagery. Keep imagery bright and visible; use restrained contrast treatment only when needed for legibility.
- Keep headings concise. Avoid long, sentence-like hero titles; use short, clear headline wording.
- Treat typography as a design element, not just translation: improve headline scale, line length, hierarchy, rhythm, and text placement throughout each section.
- Review sections before retaining them: the user removed several content sections and footers across these first demos. Do not assume a conventional footer or every standard section is automatically desirable. Retain customer-brand and export-market information where relevant, since those are established company-content priorities.

### First review observations (for traceability)
- Demo 2: removed header, sections 1, 2, 3, 6, and footer. No notes. This indicates the overall composition/sections were not accepted, but the report does not identify the exact reason for each deletion.
- Demo 3: removed header and footer. Notes rejected the writing in section 1, preferred the original Latin treatment over its Persian rewrite in section 2, and flagged Latin leftovers and weak typography in section 4.
- Demo 4: removed footer and section 2. Notes asked for no black gradient and a shorter heading in section 1; removal of Latin leftovers and improved typography in section 3; and a bolder, better Persian menu font while preserving the visual quality of the original menu.
- The second report contains cumulative repeats of earlier decisions; count each target once, not as a new independent deletion.
- Reports use positional IDs such as `section-1`; map them to the section order in the relevant HTML file before making content-specific conclusions. A deletion alone does not reveal why the user disliked that section.
