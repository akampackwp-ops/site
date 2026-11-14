# AkamPack demo review and asset rules

## Review workflow
- All demo pages in this folder use the shared `section-review.js` and `section-review.css` tools.
- In review mode, every `section`, navigation menu (`nav`), and footer has a temporary delete control and a small note icon.
- Deleting hides the target only; it does not alter the original HTML. No delete action means the target is approved.
- Notes are saved per demo and per target in browser local storage.
- Use the shared report export to collect removed targets and written notes from all reviewed demos.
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
- Award/trophy/plaque images use `t1.jpg`, `t2.jpg`, `t3.jpg` ... in their visual order.
- Never reuse the sequential general-photo filenames for brand logos, country flags, or trophies.
- Reuse the same semantic filename for the same brand/country across every demo; do not renumber based on the order in which logos or countries happen to appear.
