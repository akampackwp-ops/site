# Kaveh Content Transfer — Execution Architecture v1

This is the implementation architecture for the page/article transfer feature. It is based on the current shared editor and content repository. It describes the complete architecture. The source-side envelope builder and its tests are now implemented; HTTP routes and UI are still future stages.

## Existing code boundaries verified

- Both page and article editing use `admin/content-edit.php`; `page-edit.php` and `article-edit.php` are entry points that select the expected content type.
- The shared toolbar is `.page-workbar-main`. Existing icon-only tools use `details.page-tool`, `summary.page-tool-icon`, and `.page-tool-popover`.
- The existing editor save request is AJAX `POST` to the editor route, carries CSRF, public content ID, content type, expected source hash, metadata, category IDs, and structured `source_json`.
- `cms_content_repository_find()` returns the SQL metadata and verified private source document together, checking the SQL source path/hash against the private JSON source.
- `cms_content_repository_update()` is the established guarded write path. It checks actor permission and source hash, locks referenced media, writes the private JSON source, updates SQL metadata, synchronizes article category relations, and uses compensation on definite pre-commit failures.
- `cms_content_json_save()` validates the source, acquires the per-content file lock, checks the expected hash, writes the new current source atomically, and creates the normal immutable CMS revision.
- Article categories live in `content_categories` and `content_item_categories`; `cms_content_category_list()` returns their names/slugs/descriptions, and `cms_content_category_sync()` replaces the complete relation set within the repository transaction.
- Existing content validation helpers verify featured image records and section media. The builder's HTML section preserves its `html` string as a distinct section shape.

## Components and responsibilities

### 1. Editor UI

Modify only the shared `admin/content-edit.php` toolbar:
- Insert one additional `details.page-tool` in `.page-workbar-main`, before `.page-mode`.
- The summary is icon-only and uses the existing `page-tool-icon` and `page-tool-popover` pattern. No visible label is added to the toolbar.
- The popover exposes export and import actions and a file chooser. It displays the selected content type and a copyable Persian validation report.
- The same markup works for pages and articles; article-only category handling is selected by the server-side content type.
- Do not change the builder DOM, existing HTML blocks, SEO UI, featured-image tool, or editor save behavior.

### 2. Browser controller

Add a small dedicated `admin/assets/content-transfer.js`:
- Read the selected file as a browser `File`/text value, enforce the client-side 5 MiB limit as an early convenience check, and submit the raw bytes/text with `fetch`.
- Use same-origin credentials, `cache: no-store`, `Accept: application/json`, a dedicated content-transfer action header or fixed action field, and the existing CSRF token.
- Do not use `FormData` or `multipart/form-data`: PHP's normal multipart upload handling creates a temporary upload file before application code runs. Send the JSON file as a raw request body with `Content-Type: application/json` so the endpoint can read `php://input` in memory and enforce its byte limit before decoding.
- Clear the file input and release references after completion. Never put file text in localStorage, IndexedDB, sessionStorage, hidden form fields, analytics, or console logs.
- Export receives a JSON download response and triggers a browser download using a temporary Blob URL; revoke that URL after the download has been initiated. The CMS does not create an export file on its server.
- Render server messages as text, never as HTML. The copy action copies only the bounded Persian error report.

### 3. Dedicated endpoint

Add `admin/content-transfer.php` as a separate endpoint, not as extra actions inside the general editor save handler:
- Require authenticated `content.manage` permission, same-origin request policy, security headers, POST-only requests, CSRF validation, strict request headers/action values, and no query-string parameters.
- Accept only the fixed action values `export` and `import`. Reject unexpected request headers/fields where practical.
- For import, read `php://input` once into a bounded in-memory string, reject a body above 5 MiB before JSON decoding, then invoke the transfer service. Do not write request bytes to disk or SQL.
- For export, require a valid public content ID and expected type, load it through `cms_content_repository_find()`, and produce a JSON attachment with `Content-Disposition`, `Cache-Control: no-store`, and a safe filename. Do not expose private paths, SQL IDs, author IDs, or source hashes as transfer fields.
- Return stable JSON error objects with HTTP status appropriate to validation, authorization, conflict, and server failures. Never expose stack traces, SQL messages, local paths, or secrets.

### 4. Transfer service

`app/content_transfer.php` contains the in-memory validator and portable media conversion. `app/content_transfer_export.php` contains Persian export diagnostics and `cms_content_transfer_build_envelope()`; it loads the renderer and media helpers it needs. The builder accepts a repository-loaded item, emits the canonical v1 JSON string, adds deterministic article category descriptors, renders body-only HTML with non-source media placeholders, and validates the final output before returning it. It does not write an export file or mutate site data.

Remaining service work includes loading the item through the repository in the HTTP endpoint, import planning, and destination resolution. The service is loaded by the endpoint:
- Keep envelope parsing, schema validation, HTML consistency, category/media resolution, and portable serialization in pure/helper functions that can be unit tested without HTTP.
- Export reads only the selected item's existing verified source and metadata. Article export additionally reads its current category descriptors.
- Import validates the complete envelope and every destination dependency before calling any write method.
- Keep the transfer file's `document` as the canonical editable representation. The `html` field is a rendered review snapshot. Until deterministic HTML-to-document conversion is implemented, a changed HTML snapshot with an unchanged document is rejected. The service must not silently overwrite structured builder content with a generated single HTML block.
- Preserve the existing raw `sections[n].html` strings exactly. Rendering the snapshot may sanitize for public output, but must never replace the stored raw HTML.
- Resolve portable category descriptors to destination category IDs using exact, unambiguous matches; do not create or rename categories.
- Resolve local media only against destination media records and exact file digests. Do not fetch external URLs or create media assets during import. Existing HTTPS external section media may be preserved only where the current content validator explicitly allows it; no remote content is downloaded.
- Return a fully validated import plan containing destination metadata, content document, category IDs, expected hash, and current destination state. Do not write from the validator.

### 5. Repository write boundary

Do not call `cms_content_json_save()`, issue SQL updates, or call category sync directly from the HTTP endpoint/service.

Add a dedicated repository-level import operation (for example `cms_content_repository_import()`) that:
- Re-fetches and re-checks target identity, content type, edit permission, source hash, current status, and category/media references immediately before write.
- Preserves destination author identity, publication state, and publication timestamp. In particular, it must preserve `archived` status; the current general `cms_content_repository_update()` accepts only draft/published targets and is not sufficient as-is for a status-preserving import.
- Replaces only the selected item's transferable metadata, content document, and (for articles) complete category relation set. It must not change other items or global settings.
- Uses the existing source-file lock and guarded SQL/file update strategy. SQL metadata and category relations must roll back together; a definite pre-commit failure must restore the previous source and keep the SQL hash synchronized.
- Treats an uncertain commit result as a conflict requiring a fresh repository read; do not retry blindly.
- Does not create a transfer archive, copy the uploaded file, or add an import-specific backup. The existing `cms_content_json_save()` creates the CMS's normal immutable content revision for every successful source update; this is ordinary revision history, not a retained copy of the uploaded transfer file. If the requirement is also to suppress the normal revision for imports, that is a separate change to the core source-save contract and must be decided explicitly before implementation; do not bypass revision/rollback behavior silently.

## Data flow

### Export
1. UI requests export for the currently opened `public_id` and `content_type`.
2. Endpoint authorizes the actor and CSRF.
3. Service loads the verified item through the repository; for articles it loads portable category descriptors.
4. Service serializes metadata, structured document, rendered content-only HTML snapshot, and portable category/media descriptors.
5. Endpoint streams the JSON response. No server-side export artifact is created.

### Import
1. UI reads the chosen JSON file and sends raw request bytes.
2. Endpoint enforces authentication, CSRF, request size, and request method.
3. Service decodes and validates the envelope, exact schema, HTML/document consistency, category descriptors, and media references in memory.
4. Service loads the current destination item and captures/compares its expected source hash.
5. Service produces a validated import plan. Any error returns a structured Persian report; no write has started.
6. Repository import operation rechecks concurrency and permission, then atomically replaces the selected content fields and category relations.
7. Endpoint returns success and the new source hash. The editor updates its in-memory expected hash; it must not submit stale editor state over the imported document. Safest initial behavior is a successful import followed by a full editor reload.

## Error and response contract

- Validation errors return `ok: false`, stable `code`, JSON `path`, Persian `message`, Persian `action`, and a bounded copyable report.
- A stale source hash returns HTTP 409 with `target.concurrent_change`; do not overwrite newer edits.
- Invalid schema/semantics return HTTP 422; missing/invalid authentication or CSRF return 401/403; oversized body returns 413.
- Success returns `ok: true`, `public_id`, `content_type`, and the new `source_hash`. It does not publish/unpublish or change archived status.
- No error response contains source file contents, stack traces, internal SQL IDs, private paths, or secrets.

## Required tests before release

- Endpoint method, permission, CSRF, same-origin, query rejection, request-size, and content-type checks.
- Raw request-body path uses no PHP multipart upload and leaves no temporary transfer file in public/private storage.
- Export for page/article, content-only HTML snapshot, exact raw HTML section preservation, SEO metadata, article category descriptors, and media descriptor portability.
- Import rejects wrong type, unknown/missing keys, malformed JSON, depth/node/size limits, changed HTML snapshot without document update, invalid builder section, unknown/missing/ambiguous category, missing/ambiguous media, and stale hash.
- Successful import replaces only the selected item fields and article category set while preserving author, status, published date, other content, and global settings.
- Simulated failures at source write, SQL metadata update, category sync, and commit boundary prove that no partial state is exposed and that compensation/reconciliation behaves safely.
- UI tests verify the icon-only toolbar placement, browser download, file input reset, safe text rendering, copyable error report, and editor reload after import.


## Stage 14: direct export endpoint

The authenticated admin endpoint is `admin/content-transfer.php`. It accepts POST only, rejects query-string parameters and unexpected form fields, requires `content.manage`, validates the session CSRF token, and accepts only a valid public content ID plus an explicit `page` or `article` type.

The endpoint loads the item through `cms_content_repository_find()`, which verifies the canonical private JSON path and source hash before export. A type mismatch or missing item is rejected. It then calls `cms_content_transfer_build_envelope()` and streams the already-validated JSON as an attachment with a fixed ASCII filename based on the content type and public ID.

Responses are private/no-store. A validation rejection returns the Persian copyable export report with HTTP 422; a source/storage failure returns a generic Persian report and logs internal diagnostics server-side. The endpoint does not accept uploads and does not create temporary, public, private, or database copies of the export.


## Stage 15: editor toolbar and browser download

Both page and article editors now render the same icon-only download control in the existing `.page-workbar-main`, beside the established SEO and featured-image tools. The control is disabled until the current content has a valid persisted public ID; after the existing `cms:content-saved` event updates the ID, it becomes available.

The shared `admin/assets/content-transfer.js` sends only the CSRF token, content type, and public ID to the dedicated endpoint using same-origin POST. On success it validates that the response is a non-empty JSON blob and triggers a browser download using the server-provided ASCII filename. The blob URL is revoked after download initiation. No import file or export copy is stored by the CMS.

On failure, the server's Persian diagnostic report is displayed in a selectable dialog with a copy action. The existing editor document structure, page-builder HTML, article HTML, SEO controls, and featured-image controls are not rewritten by this integration.


## Stage 16: import file selection and local preflight

Both page and article editors now include an icon-only import tool in the existing `.page-workbar-main`. It accepts a local `.json` file and performs an early browser-side check only: file size (maximum 5 MiB), JSON parsing, exact envelope keys, format identifier/version, editor content type, ISO timestamp shape, payload keys, and basic metadata/document/HTML/category types.

Rejected files show a Persian diagnostic report with JSON paths and suggested actions. A passing file is identified in the tool as having a valid *initial structure only*. This is not the authoritative schema, media, category, HTML/document consistency, or destination validation; those checks remain mandatory on the server in a later stage.

The selected browser `File` object is held only in the page's in-memory JavaScript closure for the subsequent import stage. This stage does not upload the file, create a temporary or persistent copy, call the import endpoint, or change any content. The user can select a different file after a rejection.
