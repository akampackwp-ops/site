# CSS analysis hardening — third 30 implementation stages

Version: 2.8.0  
Scope: extension code only. Project-site HTML, CSS, and JavaScript were not modified.

| # | Stage | Result |
|---:|---|---|
| 01 | Replace regex-only pseudo parsing with a token-aware scanner | Complete |
| 02 | Ignore pseudo-like text inside quoted attribute values | Complete |
| 03 | Ignore escaped colons in CSS identifiers | Complete |
| 04 | Normalize legacy single-colon pseudo-elements | Complete |
| 05 | Preserve multiple pseudo-elements in selector identity | Complete |
| 06 | Track supported dynamic pseudo-states independently | Complete |
| 07 | Preserve functional pseudo selectors such as `:is()`, `:not()`, and `:has()` instead of stripping nested state | Complete |
| 08 | Detect functional pseudo selectors as a specificity uncertainty | Complete |
| 09 | Suppress numeric specificity comparisons when functional pseudo or escaped selector specificity is unknown | Complete |
| 10 | Carry pseudo and specificity confidence into declaration and selector records | Complete |
| 11 | Make selector-list splitting ignore commas inside CSS comments | Complete |
| 12 | Preserve commas inside quoted attribute values | Complete |
| 13 | Preserve commas inside nested selector functions | Complete |
| 14 | Preserve escaped commas inside identifiers | Complete |
| 15 | Respect escaped semicolons in declaration values | Complete |
| 16 | Respect escaped colons in declaration values | Complete |
| 17 | Respect escaped braces in selectors | Complete |
| 18 | Respect escaped braces in declaration values | Complete |
| 19 | Preserve escaped comment openers instead of treating them as real comments | Complete |
| 20 | Add regression cases for the escaped-token parser paths | Complete |
| 21 | Add a pure evaluator for nested CSS condition metadata | Complete |
| 22 | Evaluate `@media` against the current viewport without dropping inactive responsive rules | Complete |
| 23 | Evaluate `@supports` through the browser CSS capability check | Complete |
| 24 | Mark `@container` conditions unknown when container context is unavailable | Complete |
| 25 | Mark `@layer` as Cascade context rather than a boolean active condition | Complete |
| 26 | Keep `@scope` condition status unknown without full scope resolution | Complete |
| 27 | Preserve nested condition order and per-condition status in declaration records | Complete |
| 28 | Export condition evaluation and specificity confidence in conflict reports | Complete |
| 29 | Record page title, origin, language, direction, document mode, viewport, stylesheet counts, adopted style sheets, and device pixel ratio | Complete |
| 30 | Record the selected element path, detect Shadow DOM coverage gaps, and export a dedicated `page-context.json` artifact | Complete |

## Verification

The deterministic regression page contains 80 cases covering declaration relationships, selector metadata, selector-list parsing, escaped CSS tokens, media/supports/container/layer/scope condition evaluation, and large rule sets.

Static syntax, expression-injection, report serialization, and browser integration must be checked separately. A real Chrome DevTools run is still required before treating the extension as browser-verified.
