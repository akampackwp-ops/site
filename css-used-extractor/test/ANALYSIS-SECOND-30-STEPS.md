# CSS analysis hardening — second 30 implementation stages

Version: 2.7.0  
Scope: extension code only. No project-site HTML, CSS, or JavaScript files were changed.

| # | Stage | Result |
|---:|---|---|
| 01 | Separate original CSS rule identity from individual selector-list members | Complete |
| 02 | Preserve the full original selector list on every declaration record | Complete |
| 03 | Group declarations by stylesheet source and original rule ID | Complete |
| 04 | Deduplicate a rule's declarations when selector-list members are expanded | Complete |
| 05 | Compare exact duplicates using the full selector list | Complete |
| 06 | Compare the complete declaration set, not a single matching property | Complete |
| 07 | Keep conditions and pseudo target in exact-duplicate identity | Complete |
| 08 | Prevent inline style attributes from being reported as duplicate stylesheet rules | Complete |
| 09 | Index shared declarations by property, value, and priority | Complete |
| 10 | Count distinct original CSS rules rather than expanded selector rows | Complete |
| 11 | Index overlap candidates by property and actual DOM element | Complete |
| 12 | Deduplicate overlap pairs across multiple shared elements | Complete |
| 13 | Use JSON tuple keys so selectors containing punctuation cannot corrupt pair identity | Complete |
| 14 | Preserve non-transitive, pairwise overlap reporting | Complete |
| 15 | Separate a value conflict from a priority-only `!important` difference | Complete |
| 16 | Record specificity comparison only when origins are comparable | Complete |
| 17 | Record source-order comparison only when source order is known | Complete |
| 18 | Mark fetched stylesheet order as unknown when original document order cannot be reconstructed | Complete |
| 19 | Mark inline-style source order as unknown rather than inventing a sequence | Complete |
| 20 | Include inline declarations in scoped overlap analysis | Complete |
| 21 | Keep ancestor inline declarations as context-only, outside-scope records | Complete |
| 22 | Add inline style counts and inventory to the report | Complete |
| 23 | Include the selected root element in selector matching | Complete |
| 24 | Include the selected root in scope-equivalence comparisons | Complete |
| 25 | Make selector-list splitting respect escaped commas and quoted strings | Complete |
| 26 | Add a reusable CSS factoring parser that respects strings and escapes | Complete |
| 27 | Strip CSS comments without deleting comment-like text inside strings | Complete |
| 28 | Split declarations only at top-level semicolons and colons | Complete |
| 29 | Preserve case-sensitive custom properties and parse `!important` separately | Complete |
| 30 | Update report schema, documentation, release version, and regression suite | Complete |

## Verification

The deterministic test page currently contains 43 cases covering the relationship model and CSS declaration parser. The checks include grouped selectors, cross-source rule IDs, inline-vs-stylesheet comparisons, source-order uncertainty, non-transitive overlaps, custom properties, strings, comments, nested rules, and a 1,500-rule scale case.

JavaScript syntax and report serialization must be checked again after the final commit. Chrome DevTools integration still requires a real browser run after reloading the extension.
