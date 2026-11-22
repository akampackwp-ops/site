# HTML Demo and Asset Inventory — 2026-11-21

## Scope

Inventory from the `main` Git tree. This is a file-presence inventory, not a visual approval or confirmation that each asset is production-ready.

## HTML demos

- Numeric legacy demo pages: 40 (1–40).
- New-generation pages: 3 (`theme/1-new.html`, `theme/2-new.html`, and `theme/50.html`).
- Total content pages in `theme/`: 43.

| File | Size (bytes) |
|---|---:|
| `theme/1-new.html` | 12921 |
| `theme/2-new.html` | 10058 |
| `theme/50.html` | 11629 |
| `theme/1.html` | 16913 |
| `theme/2.html` | 11195 |
| `theme/3.html` | 19248 |
| `theme/4.html` | 37421 |
| `theme/5.html` | 18880 |
| `theme/6.html` | 26360 |
| `theme/7.html` | 18597 |
| `theme/8.html` | 18096 |
| `theme/9.html` | 13903 |
| `theme/10.html` | 24919 |
| `theme/11.html` | 14882 |
| `theme/12.html` | 13152 |
| `theme/13.html` | 6021 |
| `theme/14.html` | 21745 |
| `theme/15.html` | 4484 |
| `theme/16.html` | 22753 |
| `theme/17.html` | 26833 |
| `theme/18.html` | 18058 |
| `theme/19.html` | 13535 |
| `theme/20.html` | 8683 |
| `theme/21.html` | 3280 |
| `theme/22.html` | 8578 |
| `theme/23.html` | 10636 |
| `theme/24.html` | 10257 |
| `theme/25.html` | 6904 |
| `theme/26.html` | 3579 |
| `theme/27.html` | 3776 |
| `theme/28.html` | 17769 |
| `theme/29.html` | 5795 |
| `theme/30.html` | 5661 |
| `theme/31.html` | 12840 |
| `theme/32.html` | 12770 |
| `theme/33.html` | 9973 |
| `theme/34.html` | 17471 |
| `theme/35.html` | 7063 |
| `theme/36.html` | 2933 |
| `theme/37.html` | 4222 |
| `theme/38.html` | 6966 |
| `theme/39.html` | 15899 |
| `theme/40.html` | 6684 |

## New-generation page status

- `theme/1-new.html`: homepage-style page.
- `theme/2-new.html`: stretch-film product page.
- `theme/50.html`: company introduction page; created 2026-11-22 from the shared mother CSS/RTL/JS system. Its review is documented in `PAGE_50_REVIEW_2026-11-22.md`.
- These pages have automated coverage; this does not replace physical-device visual approval or management approval.

## Selected theme image directory

- WebP images: 78.
- The `.gitkeep` placeholder is excluded from this count.
- The `image-documentation/index.html` gallery references all 78 unique WebP assets exactly; no missing or stale image paths were found in the comparison.
- The gallery and README record a direct visual review of all 78 images on 2026-11-18. This confirms gallery coverage, not blanket approval of every depicted claim or logo for public use.

### Product image families

- Environment-background set: `theme/img/2.webp`–`theme/img/5.webp`.
- Gray-background set: `theme/img/2-2.webp`–`theme/img/5-2.webp`.
- Do not mix both sets in one demo.
- Factory exterior reference: `theme/img/6.webp`.

### Other named asset groups

- Brand/customer assets: `b1.webp`–`b8.webp`.
- Country assets: `k1.webp`–`k7.webp`.
- Awards: `t1.webp`–`t4.webp`.
- Logo and export map: `logo.webp`, `map.webp`.

## Shared source counts

- CSS files in repository tree: 4.
- JavaScript files in repository tree: 9.

Counts include all paths matching the extensions across the repository, not just the shared production bundle.

## Legacy review update — 2026-11-22

- All 40 legacy source pages received a four-stage static review covering pages 1–10, 11–20, 21–30, and 31–40.
- Detailed findings and overlap groups: `LEGACY_DEMO_REVIEW_2026-11-22.md`.
- Repeatable source inventory script: `theme/tests/audit_legacy_demo_inventory.py`.
- CI artifact paths: `artifacts/legacy-demo-audit/legacy-demo-inventory.md` and `legacy-demo-inventory.json`.
- Static review does not count as visual/browser approval; do not delete or merge legacy pages based on this inventory alone.

## Next review

1. Open selected HTML demos in a real browser and record their visual quality, responsive behavior, and unique useful components.
2. Compare repeated sections and preserve the strongest implementation when creating a consolidated version.
3. Verify image subject and dimensions before assigning it to a section; only use files under `theme/img/` as website assets.
4. Do not delete source demos or `theme/1-new.html` during consolidation without explicit approval.
