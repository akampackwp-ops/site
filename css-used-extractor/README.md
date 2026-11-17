# AkamPack CSS Used

A Chrome DevTools extension inspired by the CSS Used workflow.

## Install locally
1. Open `chrome://extensions`.
2. Enable **Developer mode**.
3. Click **Load unpacked**.
4. Select this `css-used-extractor` folder.
5. Open a page, press F12, select an element in **Elements**.
6. Open the **CSS Used** sidebar pane and click **Extract CSS for $0**.

## What it extracts
- CSS style rules matching the selected element or any descendant.
- Matching rules on ancestors of the selected element (including `html`, `body`, and wrapper elements), so inherited styles and ancestor context are retained.
- Nested media/supports/container/layer rules where accessible.
- Inline style attributes inside the selected subtree.
- Same-origin stylesheets and cross-origin stylesheets that the extension can fetch.

## Notes and limitations
- CSS variables are preserved as declarations when their matching rules are extracted; referenced variables defined on ancestors are included because ancestor rules are retained.
- Pseudo-class rules are included when they currently match the page state. Rules such as `:hover` that are not active at extraction time may not be detected.
- Some CSS-in-JS runtime sheets, closed shadow roots, adopted stylesheets, inaccessible browser-internal styles, and complex imported CSS may require additional handling.
- The output keeps original selectors. If a selector depends on a wrapper outside the selected element, that wrapper must also exist in the destination HTML.
- This is a local developer tool. It does not send page content to an external service.
