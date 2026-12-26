# Kaveh Admin Content Transfer — Pages, Articles, Menus and Footer

## Stage 1 of 4 — verified surfaces and transfer contract

This stage records the verified persistence boundaries before implementation. No production data is read or changed by the transfer feature.

## User-facing interaction (all four editors)

- Each editor has exactly one icon-only transfer control in its existing toolbar.
- Clicking it opens one compact dialog containing one small, initially empty paste field and a copy button below it. The field is deliberately short, single-line/low-height, and has no visible full-JSON preview or scrolling content.
- The copy button generates the current item's JSON only when clicked and copies it directly to the clipboard. The JSON is not embedded in page HTML, hidden inputs, local/session storage, or a server-side file.
- The user pastes the ChatGPT-corrected JSON into the same field and chooses Apply. Validation is authoritative on the server. Any error leaves the destination unchanged and returns a Persian, copyable report with JSON paths.
- Do not expose separate user-facing “Import” and “Export” tools or a file chooser. The dialog labels should be concise and task-oriented.
- The transfer dialog and its JSON value are created/read lazily. Do not fetch or serialize the JSON on editor page load.
- After successful apply, reload the current editor so no stale in-memory form state can overwrite the imported document.

## Existing page/article surface (verified)

- Both use `admin/content-edit.php`, selected by `content_type=page|article`.
- Canonical persistence is the content repository plus private JSON source. The repository's guarded update path checks the source hash and synchronizes SQL metadata, private JSON, media references, and article categories.
- Existing v1 envelope is `kaveh-content-transfer`, version 1. Its page/article contract and portable media/category descriptors remain unchanged.
- Page/article transfer replaces only the selected item's transferable fields. It preserves destination identity, author, status, and publication state; article categories are resolved by exact portable descriptors.
- The currently existing export endpoint only accepts page/article and returns an attachment. It must be extended with a response mode suitable for in-memory clipboard copying, without creating a file.

## Existing menu surface (verified)

- Admin editor is `admin/menus.php?id=<numeric menu id>`; permission is `menus.manage`.
- `cms_menu_repository_find(PDO, int)` returns menu identity and fields `name`, `slug`, `status`, `custom_html`, `template_key`, `overlay_enabled`, `sticky_enabled`, plus ordered `items`.
- Menu item fields are `parent_id`, `title`, `link_type`, `content_id`, `url`, `target`, `status`, and `sort_order`. Parent IDs and content IDs are installation-local and must never be copied as portable identifiers.
- Dynamic menu links point to published destination pages. A portable transfer must represent them by a page slug descriptor, then resolve that slug exactly at the destination; static links retain their validated URL.
- Menu identity (database ID), timestamps, and installation-specific page IDs are not transferable.
- Menu custom HTML is stored separately from ordered menu items. Existing save logic sanitizes HTML. Transfer validation must reject unsafe HTML rather than silently rewriting it; preserve accepted HTML text exactly through serialization and import only if the existing security policy accepts it.
- A menu transfer replaces the selected menu's transferable settings and complete ordered item set. It must not create/delete other menus, change the primary-menu setting, or alter unrelated site settings.

## Existing footer surface (verified)

- Admin editor is `admin/footer.php`; permission is `menus.manage`.
- Footer source is `site_settings.footer_html`; optional navigation setting is `site_settings.footer_menu_slug` when the navigation-appearance schema is available.
- Footer HTML is edited as a single custom HTML source and is limited to 512 KiB. Existing save path validates and sanitizes it and locks referenced media.
- Transfer must carry the footer HTML and optional footer-menu slug as portable values. It must not include or replace unrelated site settings, footer template/global appearance, site name, or any other setting.
- The selected footer menu slug must resolve to an existing published menu at the destination. If it does not, reject the whole transfer before any write.
- HTML is not reformatted or rewritten by the transfer serializer. The server validates the exact pasted source against the existing footer security rules before mutation.

## Transfer envelope for menus and footer

Keep page/article v1 untouched. Add a separate strict v1 envelope for the two settings-based surfaces:

- `format`: `kaveh-admin-transfer`
- `format_version`: integer `1`
- `content_type`: `menu` or `footer`
- `exported_at`: ISO-8601 timestamp with offset
- `content`: exact type-specific object

Menu payload keys: `metadata`, `items`, `custom_html`, `appearance`.
- `metadata`: `name`, `slug`, `status` (descriptive only; import preserves destination publication status).
- `items`: ordered array; each item contains `parent_ref`, `title`, `link`, `target`, `status`, `sort_order`. `link` is either a static validated URL or a dynamic published-page slug descriptor. No numeric DB IDs.
- `custom_html`: exact source string.
- `appearance`: supported `template_key`, `overlay_enabled`, `sticky_enabled`; reject unsupported keys/values.

Footer payload keys: `html`, `footer_menu_slug`. Use null/empty string when the optional setting is unavailable or unset; never include other site settings.

## Safety and atomicity requirements

- All input is UTF-8 JSON with bounded size, depth, node count, exact root and payload keys, and bounded arrays/strings.
- Validate the complete envelope, every menu parent reference, item hierarchy/depth, link target, dynamic page slug, footer menu reference, and HTML policy before starting writes.
- Parent references inside the portable menu item list are stable local transfer references (not source IDs); resolve them to destination item IDs only inside the destination transaction.
- Menu import is a complete replacement of the selected menu's item set and transferable fields, not append/merge. Preserve destination menu ID and publication status. Do not modify global primary-menu selection.
- Footer import changes only `footer_html` and, when supported, `footer_menu_slug`; it does not change unrelated settings.
- Use one database transaction per apply. Recheck permission and target identity immediately before mutation. On any failure, roll back every affected row. Never partially apply.
- No uploaded file, temp file, transfer backup, or JSON persistence. The ordinary CMS source/revision behavior remains subject to the existing repository contract.
- All error reports are Persian, bounded, and copyable; include stable error code, JSON path, explanation, and corrective action. Do not expose SQL, stack traces, private paths, or secrets.

## Four-stage implementation plan

1. **Verified architecture and contracts** — this document; inspect actual repositories and editor boundaries.
2. **Shared compact copy/paste dialog** — one icon and lazy dialog for page, article, menu, footer; copy action returns current JSON directly to clipboard. No full JSON preview, no file chooser.
3. **Strict import/apply services** — page/article reuse existing v1 validator and guarded repository boundary; menu/footer add strict schemas, exact dependency resolution, full validation before transaction, atomic replacement.
4. **Regression and Actions** — focused PHP tests, JS syntax/UI checks, full PHP/Windows/expanded UI+SEO workflows; fix every failing check and verify all latest runs are green on main.


## Stage 2 implementation — compact shared dialog

Implemented on `main`:
- Replaced the two page/article file-based controls with one icon-only transfer control per editor.
- Added the same icon to the menu and footer workbars.
- Added one shared deferred script to all four editor surfaces.
- The script creates the dialog only when the icon is clicked. Its only input is a one-row, fixed-height paste field; it does not render the JSON value.
- Page/article copy currently requests the existing v1 JSON endpoint in memory and writes the response directly to the clipboard. It does not create a download or store JSON in browser storage.
- Menu/footer controls and the shared dialog are present; their serialization endpoint and Apply action are completed in Stage 3. Apply remains deliberately disabled until the server-side atomic import exists.
- Removed the prior file chooser and local file-preflight workflow.
- Added regression assertions for the four icon surfaces, compact dialog, clipboard copy, and absence of file uploads/browser persistence.

No existing authored page, article, menu, or footer HTML was rewritten by this UI change.


## Stage 3 implementation — copy, validate and apply

Implemented:
- The shared endpoint now copies page/article, menu and footer envelopes in memory. The JSON is returned without a file attachment or server-side file.
- The same endpoint accepts raw JSON in an `application/json` request for Apply; no multipart upload or temporary transfer file is used.
- Page/article Apply reuses the strict v1 validator, exact category descriptors, physical SHA-256 media resolver and the existing guarded content repository update. Destination status/publication date are retained; archived targets are rejected.
- Menu export converts database item IDs into portable item references and dynamic page links into exact page-slug descriptors. Apply resolves destination published pages, reconstructs the parent tree, replaces the selected menu's complete item set and transferable appearance/custom HTML, while preserving the destination menu's publication status and global primary-menu setting.
- Footer export/import is restricted to `footer_html` and optional `footer_menu_slug`. A footer menu must resolve to a published destination menu. No unrelated settings are written.
- Menu and footer HTML is accepted only when the destination sanitizer leaves it byte-identical; unsafe or rewriting HTML is rejected rather than silently altered. Embedded media in menu/footer custom HTML is rejected so source-install URLs cannot leak or be fetched.
- Permission and CSRF are checked server-side; content updates use the existing optimistic source-hash path and menu/footer updates use database transactions and permission locks.
- All failures return a Persian report and do not intentionally leave a partial update. No import/export files or browser storage are created.

Important compatibility behavior:
- Category descriptors and media descriptors must resolve exactly in the destination; this feature does not create categories, download media, or copy media bytes.
- Menu and footer custom HTML containing embedded images/video/CSS `url()` is rejected with a path-specific report. Move such media into the supported media library/content structures before transferring.
- Menu identity/status and global primary-menu selection are not replaced. Footer transfer does not change footer template or other site settings.

Regression coverage now includes strict menu/footer envelopes, portable parent references, missing-parent rejection, four-surface endpoint wiring, exact media resolution, and the compact copy/paste UI.
