# Site Code Analyzer 2.9.0

این افزونه برای تحلیل CSS صفحه واقعی از داخل Chrome DevTools ساخته شده است.

## نصب افزونه در Chrome

1. مخزن پروژه را روی سیستم دریافت کنید.
2. وارد `chrome://extensions` شوید.
3. گزینه **Developer mode** را روشن کنید.
4. روی **Load unpacked** بزنید.
5. پوشه `css-used-extractor` را انتخاب کنید.
6. صفحه تست را باز کنید:
   `css-used-extractor/test/combined-home-product-elem.html`
7. DevTools را با F12 باز کنید، به تب **Elements** بروید و یک سکشن یا عنصر را انتخاب کنید.
8. در ستون کناری Elements، پنل **Site Code Analyzer** را باز کنید. اگر پنل دیده نمی‌شود، پنل‌های کناری را اسکرول کنید.
9. برای تحلیل دوباره، دکمه «تحلیل دوباره عنصر انتخاب‌شده» را بزنید.

## صفحه تست ترکیبی

فایل `test/combined-home-product-elem.html` محتوای اصلی `theme/home.html`، `theme/product.html` و `theme/elem.html` را در یک صفحه گردآوری می‌کند و مستقیماً از `theme/style.css` و `theme/rtl.css` استفاده می‌کند. فایل‌های اصلی سایت تغییر نکرده‌اند. مسیر تصاویر در نسخه تست به پوشه اصلی `theme/img` اشاره می‌کند.

این فایل یک محیط تست CSS است؛ اسکریپت اصلی سایت عمداً اجرا نمی‌شود تا تداخل تعاملات سه صفحه روی آزمایش selectorها اثر نگذارد.

## امکانات نسخه 2.0

- استخراج قوانین CSS مرتبط با عنصر انتخاب‌شده، فرزندان آن و والدهای مؤثر
- خواندن stylesheetهای قابل‌دسترسی و تلاش برای دریافت stylesheetهای cross-origin
- نگهداری inline styleهای عنصر انتخاب‌شده، فرزندان و والدها
- نگهداری تعریف‌های `@font-face` برای font-familyهای استفاده‌شده در CSS استخراجی
- پیشنهاد ساده‌سازی مسیرهای descendant مانند `.a .b .c .d a.link`، فقط وقتی نتیجه انتخاب عناصر در کل سند دقیقاً یکسان بماند
- علامت‌گذاری پیشنهادهایی که Specificity آن‌ها تغییر می‌کند به‌عنوان «نیازمند بررسی»
- گزارش declarationهای تکراری و ویژگی‌هایی که چند مقدار متفاوت دارند
- نمایش HTML فعلی عنصر انتخاب‌شده در کنار CSS استخراج‌شده
- ساخت پیش‌نمایش HTML با حذف کلاس‌هایی که در CSS قابل‌خواندن و ارجاع‌های مستقیم JavaScript پیدا نشده‌اند؛ این کلاس‌ها فقط کاندید بررسی‌اند و حذف آن‌ها تأییدشده یا خودکار نیست
- کپی HTML پیشنهادی برای بررسی دستی
- کپی و ذخیره CSS استخراج‌شده

## CSS relationship model — version 2.7.0

The analysis report separates four different concepts:

- **Exact duplicate rules**: the selector, complete declaration set, pseudo target and recorded conditions must match.
- **Shared declarations**: the same property/value appears in separate rules; this is not counted as a complete duplicate rule.
- **Possible overlaps**: differing values for the same property match at least one common DOM element. Pairs are reported independently to avoid transitive, unrelated groups.
- **Cascade candidates**: only pairs with the same pseudo target and recorded conditions are marked as candidates. For comparable contexts, the analyzer assesses the winner using importance, specificity, and known source order; it returns unknown when evidence is insufficient.

Nested conditions such as `@media`, `@supports`, `@container` and `@layer` blocks are retained with each declaration. Pseudo-elements, pseudo-states and `!important` are considered separately.

The combined test fixture's own CSS is excluded from project analysis when its dedicated harness comment is detected. It remains visible in `source-inventory.json` with status `excluded`. Run `test/analysis-model-tests.html` in a browser to execute the 110 deterministic regression cases.

## Additional hardening — version 2.8.1

The third hardening pass adds token-aware pseudo parsing, conservative functional-pseudo specificity, escaped CSS delimiter handling, explicit media/supports/container/layer/scope condition status, and reproducible page/scope context in reports.

## Additional hardening — version 2.7.0

- Rule identity is based on stylesheet source and original CSS rule ID; selector-list members from one rule are not treated as separate CSS rules.
- Exact duplicate detection compares the full original selector list, complete declaration set, conditions and pseudo target.
- Shared declarations and overlap pairs are indexed by property and actual DOM element to avoid broad all-pairs scans.
- Inline style declarations are analyzed as a separate author-inline origin. Ancestor inline styles are retained as context, not treated as declarations on descendants.
- Source-order comparisons are marked unknown for fetched stylesheets and inline declarations when their original order cannot be established.
- The selected root element is included in scoped selector matching.
- The factor parser respects strings, comments, parentheses, colons, semicolons, case-sensitive custom properties and `!important`.
- Selector-list splitting respects escaped commas.
- The regression page runs 36 deterministic model and parser cases.

## محدودیت‌ها و احتیاط‌ها

- این نسخه فقط پیشنهاد ساده‌سازی می‌دهد؛ selectorهای اصلی را در فایل سایت تغییر نمی‌دهد.
- ساده‌سازی selectorهای دارای pseudo-class، pseudo-element، attribute selector، گروه selector و combinatorهای `>`, `+`, `~` عمداً محدود شده است.
- یکسان بودن مجموعه عناصر انتخاب‌شده در DOM فعلی، به‌تنهایی تضمین نمی‌کند رفتار در DOM آینده یا همه stateهای JavaScript یکسان باشد.
- Cascade winner assessment is calculated only when origin, active conditions, specificity, and source order are comparable. Layer/origin uncertainty, inheritance, and interactive states outside the inspected DOM remain review constraints; unresolved cases stay unknown.
- CSSهای تزریق‌شده در آینده توسط JavaScript و حالت‌هایی که در لحظه تست فعال نیستند ممکن است در استخراج فعلی دیده نشوند.
- تحلیل ارجاع کلاس‌ها به stylesheetهای قابل‌خواندن و متن JavaScript موجود در صفحه محدود است؛ فایل‌های JavaScript خارجی، کلاس‌های ساخته‌شده در زمان اجرا، کدهای پویا و CSSهای غیرقابل‌دسترسی ممکن است ارجاع‌هایی داشته باشند که این نسخه نمی‌بیند.
- پیش‌نمایش HTML ممکن است کلاس مهمی را به‌اشتباه کاندید حذف معرفی کند؛ هرگز آن را بدون مقایسه و تست دستی جایگزین HTML اصلی نکنید.
- قبل از جایگزین‌کردن CSS یا HTML اصلی، خروجی را بررسی و در نسخه جداگانه تست کنید.

## فایل‌ها

- `manifest.json`: تنظیمات افزونه
- `devtools.html` و `devtools.js`: اتصال پنل به Chrome DevTools
- `sidebar.html` و `sidebar.js`: رابط و موتور تحلیل
- `analysis-model.js`: shared CSS duplicate/overlap model and safe declaration parser
- `test/analysis-model-tests.html`: deterministic regression test page (110 cases)
- `test/ANALYSIS-30-STEPS.md`: 30-stage hardening record
- `test/ANALYSIS-SECOND-30-STEPS.md`: second 30-stage hardening record
- `test/ANALYSIS-THIRD-30-STEPS.md`: third 30-stage hardening record
- `background.js`: دریافت stylesheetهای خارجی
- `test/combined-home-product-elem.html`: صفحه آزمایش ترکیبی سه صفحه نمونه پروژه


## Runtime and resource-fetch hardening — version 2.8.1

- Analyzer execution now handles synchronous errors, callback failures, missing DevTools callbacks, and render failures without leaving the Analyze button locked.
- External CSS/JS fetching omits ambient cookies, rejects unsafe URL forms, and bounds URL count, response size, request duration, and concurrent fetches.
- Response bodies are size-limited while streaming where supported.
- The fourth 30-stage hardening record is in `test/ANALYSIS-FOURTH-30-STEPS.md`; the fifth is in `test/ANALYSIS-FIFTH-30-STEPS.md`.
- The deterministic model/parser regression page executes 110 cases. Live Chrome integration remains a separate required test.


## Selection-change reliability — 2.8.6
Element selection changes received while an analysis is running are queued. After the active run finishes, the analyzer automatically reruns against the latest Elements selection instead of silently dropping the selection event.


### Version 2.8.6
- Elements matched only by the universal `*` selector are separated from elements matched by specific selectors. Universal CSS rules remain in the extracted stylesheet.
- Potential overlaps are grouped by selector pair, with affected properties listed together.
- Same-context cascade candidates are separated from unresolved overlaps; currently inactive conditions are excluded from simultaneous-overlap findings. The winning declaration is assessed only when origin, active conditions, specificity, and source order are comparable; otherwise the result remains unknown.

- The regression harness now contains 85 passing cases, including multi-property selector-pair grouping and exclusion of inactive media overlaps.


### Version 2.8.6
- The main report no longer duplicates large declaration and overlap arrays; relationship details are stored only in `duplicates-and-conflicts.json`.
- Relationship exports have safe size limits and preserve total/exported/truncated counts so large-page reports remain readable without silently hiding truncation.
- Repeated sample elements and verbose per-group details are bounded to prevent whole-page reports from growing to tens of megabytes.


### Version 2.8.6
- Cascade-candidate and unresolved-overlap groups are now mutually exclusive. If any property in a selector-pair group still needs priority review, the entire group is placed in unresolved rather than counted twice.
- Added a regression case to verify the two buckets do not overlap.


## Version 2.9.0 — Cascade winner assessment
- Adds per-property winner assessment for overlapping declarations in the same active context, using `!important`, specificity, and known source order.
- Keeps the result `unknown` when specificity, source order, layers, or conditions are insufficient; it never guesses a winner.
- Multi-property groups can report a consistent winner, `mixed` winners, or an unknown/partial result.
- Adds regression coverage for priority, specificity, source order, and uncertainty.


## Version 2.10.0 — Qualified selector coverage
- Element coverage is no longer based on every non-universal selector. Matches are separated into qualified, structural, broad tag, and universal categories.
- The primary coverage metric now counts elements matched by qualified selectors; broad selectors such as `section` or `:root` cannot inflate it on their own.
- Source order is considered comparable only when both values are present and numeric.
- Adds nine selector coverage classification regression cases.


## Version 2.10.0 — Identical declaration block grouping
- Adjacent rules with equal specificity and fully identical declaration blocks are separately marked as a low-risk grouping opportunity.
- Partial factoring remains review-only because moving residual declarations can affect shorthand/longhand interactions and cascade order.
- Grouping suggestions are suppressed when multiple sources or conditional/layer/structural at-rules are present.


### Version 2.10.0 proposal artifacts
- `proposed.html`: proposed HTML; only high-confidence ARIA cleanup is applied to this preview.
- `proposed.css`: CSS grouping proposals, with fully identical blocks marked low-risk and partial factoring marked review-required.
- `changes.json`: proposed changes and their status; no CSS proposal or class removal is automatically applied to the site.
- `css-refactors.json` and `selector-coverage.json`: detailed refactoring proposals and selector coverage classifications.


- Priority-only differences are reported separately from value conflicts and from unresolved overlaps.


### Interpreting selector coverage in version 2.10.0
- `matchedElements` and `elementCoverageRatio` count only elements matched by `qualified` selectors, such as class, ID, attribute and pseudo-class selectors.
- Broad tag selectors such as `body`, `main`, `div` and `:root` are reported separately as `broad`.
- Relational selectors such as `main article` and `section > article` are reported separately as `structural`.
- `selectorMatchedElements` counts elements matched by any non-universal selector; it is not the qualified-coverage metric.
- None of these ratios alone proves that a declaration wins the final cascade or is visibly applied.
