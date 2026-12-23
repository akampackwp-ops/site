# Public page, chatbot and lightbox audit

Scope: `akampack/assets/`, the public chatbot package, published-page asset delivery, and the theme's certificate/about/exhibition viewers.

## 30-stage checklist

| # | Audit area | Status |
|---:|---|---|
| 01 | Map dynamic, generated-static and theme-template page delivery paths | Complete |
| 02 | Verify public script execution order and cache references | Complete |
| 03 | Check JavaScript parse integrity and IIFE boundaries | Complete |
| 04 | Keep page interactions independent from the global site script | Complete |
| 05 | Add per-feature error boundaries so one broken feature cannot disable the rest | Complete |
| 06 | Verify certificate, trophy and data-lightbox image selectors | Complete |
| 07 | Rebuild a missing or incomplete certificate viewer | Complete |
| 08 | Prevent image-link navigation when opening the viewer | Complete |
| 09 | Rebuild the about-video viewer from its trigger metadata | Complete |
| 10 | Rebuild the exhibition viewer from its trigger metadata | Complete |
| 11 | Synchronize existing exhibition players with current trigger sources | Complete |
| 12 | Cover stale or mismatched exhibition player lists | Complete |
| 13 | Support generic data-open lightboxes | Complete |
| 14 | Support Escape-key close behavior | Complete |
| 15 | Keep keyboard focus inside open dialogs | Complete in code; browser run pending |
| 16 | Restore focus to the opener after close | Complete in code; browser run pending |
| 17 | Close dialogs from the backdrop and release page scroll lock | Complete in code; browser run pending |
| 18 | Guard malformed internal anchor encoding | Complete |
| 19 | Validate local and HTTPS video URLs in the renderer | Complete |
| 20 | Reject traversal and encoded path-separator video URLs | Complete |
| 21 | Preserve safe data-video-src metadata while sanitizing player markup | Regression test added |
| 22 | Verify chatbot initialization against incomplete DOM and storage state | Complete |
| 23 | Validate restored visitor and message history before rendering | Complete |
| 24 | Verify launcher, dialog ARIA state and initial focus | Complete in code; browser run pending |
| 25 | Audit chatbot mobile layout and theme-style isolation | CSS updated; browser run pending |
| 26 | Allow only the chatbot public endpoint through the inherited modules denial | Apache 2.4 access test passed |
| 27 | Serve chatbot CSS, JS and icon before database/module runtime bootstrap | Complete |
| 28 | Deliver chatbot stylesheet in the document head and escape complete asset URLs | Complete |
| 29 | Add static, PHP and Playwright regression coverage; hash-version published assets | Static checks passed; PHP lint passed; CI runner did not provide job steps/logs |
| 30 | Verify the actual XAMPP database page and run the complete browser suite against the real generated page | Pending local runtime verification |

## Important delivery notes

- The direct file path under `modules/chatbot/img/` is intentionally denied. The public icon URL is `modules/chatbot/public.php?asset=icon`.
- The chatbot public endpoint must remain explicitly granted in `modules/chatbot/.htaccess`, because `modules/.htaccess` denies access by default.
- Published HTML now receives a cache token derived from the actual CSS/JS file contents, including root-relative `/akampack/assets/...` references. This avoids stale cached scripts when the CMS release number has not changed.
- The private generated HTML and database content in the user's local XAMPP installation are not part of this repository. A repository audit cannot confirm their exact saved `data-video-src` values or local PHP/Apache configuration.
- Do not mark stage 30 complete until the local XAMPP page is tested in a browser and the chatbot asset endpoint returns the expected CSS, JavaScript and WebP responses.
