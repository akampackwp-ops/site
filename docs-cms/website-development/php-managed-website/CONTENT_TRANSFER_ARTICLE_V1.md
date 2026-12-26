# Kaveh Content Transfer — Article Schema v1

This is the type-specific contract for `content_type: "article"` in `CONTENT_TRANSFER_FORMAT_V1.md`.

## Exported article payload

The envelope's `content` object contains exactly:

- `metadata`: portable article metadata.
- `document`: the complete persisted article content tree, preserving supported structure and order.
- `html`: rendered article content only; a review snapshot, not an independent source of truth.
- `categories`: portable category descriptors, never source database IDs.

## metadata

Required keys:

- `title`: string, 1–360 Unicode characters.
- `slug`: string, valid portable slug up to 190 characters.
- `excerpt`: string, within the CMS 65,535-byte limit.
- `seo_keyword`: string, up to 255 Unicode characters.
- `seo_title`: string, up to 360 Unicode characters.
- `seo_description`: string, up to 500 Unicode characters.
- `robots`: string or null; if present, one of `index,follow`, `index,nofollow`, `noindex,follow`, `noindex,nofollow`.
- `published_at`: ISO 8601 timestamp with explicit timezone offset, or null. It is descriptive transfer metadata; importing must not silently publish a draft. The destination's current status is preserved unless the user explicitly chooses a supported status action in the import UI.

Do not export author IDs, internal content IDs, source hashes, private JSON paths, revision IDs, or installation-specific URLs.

## document and HTML

`document` is the article's complete `source_document.content` object. It must preserve all supported fields, section order, text, HTML source, and structured content. The current content model supports legacy `body` and ordered `sections`, including `hero`, `text`, `image_text`, `cards`, and `html` sections. Featured image data is part of the content document.

The CMS renderer uses the same content renderer for page and article bodies. For HTML sections it sanitizes markup for public rendering. Therefore:
- Preserve the original stored `sections[n].html` bytes/text in `document`; do not replace them with the sanitized render.
- `html` is generated from the CMS renderer and represents the content body only, without site header, navigation, footer, or global chrome.
- A change to `html` without a corresponding valid change to `document` must not be silently ignored. Until a deterministic, schema-safe HTML-to-document conversion exists, reject that mismatch with a clear Persian error.
- Do not infer that the renderer's sanitized output can be round-tripped into the original builder document.

## categories

`categories` is an ordered JSON array of portable descriptors. Each descriptor contains:

- `name`: exact category display name.
- `slug`: category slug.
- `description`: string (empty when absent).

Never export the source category's numeric database ID or translation-table IDs.

On import, resolve each descriptor against the destination's central `content_categories` table. Resolution must be deterministic and unambiguous (prefer exact slug plus exact name; if a slug exists with a different name, or multiple plausible matches exist, reject and explain the conflict). Do not create categories automatically, rename categories, or silently map by a loose name match. A missing category rejects the whole import and reports its array index and identifying fields so the user can create/map it explicitly and retry.

After all categories resolve, replace the article's category relation as a complete set, including clearing all existing categories when the imported array is empty. Duplicate descriptors and duplicate resolved destination IDs are invalid. The category relation update must occur in the same SQL transaction as article metadata and source JSON.

The current CMS model has article categories but no separate tag taxonomy. Version 1 therefore has no `tags` field. Reject unknown `tags` data rather than pretending tags are supported.

## featured image and section media

The article's `document.featured_image` and section media references must be portable and destination-resolvable. Source installation media IDs and absolute/source-base-path URLs are not portable identities.

The export format must describe media using a content digest (SHA-256), media type, byte size, original filename, and alt text where applicable. Import resolves these descriptors against the destination media library using an exact digest-and-type match. If no unique existing destination asset matches, reject the import and report the exact JSON path. Do not fetch arbitrary remote URLs, import binaries as a side effect, or silently drop a missing featured image or section asset.

Until the media resolver is implemented and tested, the transfer implementation must fail closed for media it cannot resolve; it must not claim that a source `public_id` is portable across installations.

## Import behavior

Import replaces only the destination article's:
- title, slug, excerpt;
- SEO keyword, SEO title, SEO description, and supported robots metadata;
- full article content document and featured-image association;
- complete category relation set.

It does not change author identity, publication status/date by implication, other articles/pages, category definitions, global settings, theme assets, navigation, header, or footer.

Before writing, validate the entire envelope, metadata, document, HTML representation, category descriptors and destination resolution, all media references, and the destination source hash. Any failure rejects the entire import. No SQL relation, metadata field, or private JSON source may be partially updated. SQL and private JSON writes must share a rollback-safe repository transaction.

## Current implementation findings

- Article content is stored through the same shared content-document pipeline as pages.
- The repository already has a many-to-many article-category relation and a validator that rejects unknown category IDs. Transfer code must resolve portable descriptors to destination IDs before calling that repository layer.
- Featured images currently use a media `public_id` plus a URL derived from the current installation's `CMS_BASE_PATH`; this confirms that exporting the raw current descriptor is not cross-installation safe.
- The renderer sanitizes HTML sections for public output. Preserve raw document HTML separately from the rendered review snapshot.
- There is no independent tag model in the inspected content repository/schema contract.

This specification does not claim that export/import endpoints or media digest resolution are implemented.


## Implemented source export assembly

The article export builder reads the integrity-checked repository item and its complete category relation. Category descriptors are emitted in deterministic category-ID order with exact name, slug, and description values. Stored UTC publication time is represented as an explicit ISO 8601 UTC value; it does not cause a draft to be published. The complete document, body-only HTML snapshot, and all required media descriptors are assembled into the v1 envelope and validated before the JSON string is returned. The process is read-only and stores no export file.
