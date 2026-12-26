# Kaveh Content Transfer — Page Schema v1

This page schema is the type-specific contract for `content_type: "page"` in `CONTENT_TRANSFER_FORMAT_V1.md`.

## Exported page payload

The envelope's `content` object contains exactly these members:

- `metadata`: portable page metadata.
- `document`: the complete persisted page content document, copied as structured JSON without flattening, reordering, rewriting, or dropping supported fields.
- `html`: a UTF-8 HTML rendering of the page's content area only. It is included so an external reviewer (including ChatGPT) can inspect the complete rendered page content. It must not include the site header, navigation/menu, footer, admin controls, or theme-wide chrome.

### metadata

Required keys:

- `title`: page title, string, 1–360 Unicode characters.
- `slug`: page slug, string, 1–190 characters, portable URL slug.
- `excerpt`: string, up to 65,535 bytes / CMS metadata limit.
- `seo_keyword`: string, up to 255 Unicode characters.
- `seo_title`: string, up to 360 Unicode characters.
- `seo_description`: string, up to 500 Unicode characters.
- `robots`: string or null; when present, one of `index,follow`, `index,nofollow`, `noindex,follow`, `noindex,nofollow`.

Page payloads do not contain article category or tag assignments. A non-empty taxonomy assignment in a page payload is invalid.

### document

`document` is the current CMS page content tree (the object stored as `source_document.content`), not the private storage envelope. Do not export the source installation's `content_id`, revision, private path, source hash, author ID, or database IDs.

The current page model supports, among other validated members:

- `title` and ordered `sections`.
- `featured_image` as a portable media descriptor.
- `template_assets` only when its value is an explicitly supported trusted profile.
- Existing supported section types: `hero`, `text`, `image_text`, `cards`, and `html`.
- An `html` section contains its exact HTML source in `sections[n].html`; preserve whitespace, tag order, attributes, classes, and inline styles exactly.

The implementation must use the CMS's current content-document validator as the authority for supported keys, section fields, field limits, and nested structures. It must not silently strip unknown fields or coerce malformed structures.

### html rendering

`html` is a review/rendering snapshot of the content area, not a second independent source of truth. It is generated from `document` using the same content renderer used by the CMS, with the same trusted content rendering rules. It excludes site chrome and does not contain theme header, menu, footer, editor toolbar, or global navigation.

The import contract must avoid ambiguity when ChatGPT edits HTML:
- If `document` is unchanged and `html` is unchanged, import the original structured document exactly.
- If the transfer format's editable HTML representation is changed, the importer must either have an explicit, deterministic HTML-to-page-document conversion that is validated against the current CMS schema, or reject the file with a clear error explaining that the HTML edit cannot be safely mapped to the page builder.
- It must never silently ignore a changed `html` snapshot while importing the unchanged `document`.
- It must never replace a structured page with a single HTML section unless the format explicitly marks that conversion and the resulting HTML section passes all current HTML/media/security checks.

The UI and ChatGPT-facing instructions should make clear which representation is editable until a deterministic conversion is implemented. Do not claim that editing the rendered snapshot changes the stored page unless the importer actually maps it.

## Featured image portability

The export file stores the strict portable media descriptor `{sha256, mime_type, byte_size, filename, alt_text, role}` with `role: "featured_image"`. It contains no source database ID, public ID, URL, storage path, or installation identifier. The source exporter resolves the local featured-image public ID, independently resolves the document URL to the same registered media item, and verifies the physical file before calculating SHA-256. A missing, corrupt, mismatched, remote, or unregistered source media reference rejects the entire export.

The importer resolves the descriptor against the destination media library and rejects missing or ambiguous assets. It does not download arbitrary remote URLs or create media files as an incidental side effect of a content import.

## Import behavior

A page import replaces only the destination page's:
- title and slug;
- excerpt;
- SEO keyword, SEO title, SEO description, and supported robots metadata;
- full page content document, including its section order and featured-image association.

It never changes article categories/tags, site settings, homepage selection, global theme assets, navigation, header, footer, or any other content item.

Before writing, validate the entire envelope, metadata, document, HTML representation, media references, and destination concurrency token. Any error rejects the whole import. The existing page remains unchanged.


## Implemented source export assembly

The page export builder reads the integrity-checked repository item, maps its metadata, preserves the source document, creates the rendered body-only HTML snapshot, assembles the v1 envelope, and validates the final JSON before returning it. Structured media URLs in the HTML review snapshot are replaced by SHA-256 review placeholders; the source document itself receives portable media descriptors and keeps custom HTML byte-for-byte unchanged. No export file is stored by the CMS.
