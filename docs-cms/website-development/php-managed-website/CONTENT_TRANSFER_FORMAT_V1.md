# Kaveh Content Transfer Format — Version 1

## Purpose

This document defines the stable outer envelope for exporting one Kaveh page or article, editing that file outside the CMS (including with ChatGPT), and importing the edited result into an existing content item.

The transfer file is the user's portable backup. The CMS must not retain an uploaded transfer file, create an import archive, or leave temporary import files in public or private storage.

## Canonical envelope

Every transfer file is a UTF-8 JSON object with exactly these top-level keys:

- `format`: the literal string `kaveh-content-transfer`.
- `format_version`: the integer `1`.
- `content_type`: either `page` or `article`.
- `exported_at`: an ISO 8601 timestamp with an explicit UTC offset.
- `content`: a non-empty JSON object containing the transferable content and metadata.

Example (illustrative only; the type-specific `content` schema is defined by the page/article export stages):

```json
{
  "format": "kaveh-content-transfer",
  "format_version": 1,
  "content_type": "page",
  "exported_at": "2026-12-26T10:00:00+03:30",
  "content": {
    "title": "Example page"
  }
}
```

## Validation rules

1. The root must be a JSON object, not an array or scalar.
2. All five keys above are required; unknown top-level keys are rejected in version 1.
3. `format` must match exactly and `format_version` must be the integer `1`. Unknown versions are rejected with a Persian, actionable error.
4. `content_type` must be exactly `page` or `article`, and must match the destination editor's content type.
5. `exported_at` must be a valid ISO 8601 timestamp with an explicit offset.
6. `content` must be a non-empty JSON object. Its required fields, limits, and nested validation are defined by the corresponding page/article schema.
7. Invalid UTF-8, malformed JSON, excessive nesting, excessive node counts, oversized fields, and unsupported value types are rejected before any write begins.
8. Validation errors identify the JSON path (for example, `content.seo.title`) and explain the problem in Persian. The UI provides a copyable error report.
9. A rejected file must not change SQL rows, private content JSON, category relationships, media records, or any other existing content state.

## Portability and identity

- The envelope deliberately contains no destination database ID, private JSON path, revision number, source hash, author ID, or installation-specific storage path.
- Source installation identifiers must never be trusted as destination identifiers.
- Type-specific media references must be resolved and validated against the destination media library before import.
- Article taxonomy values must be represented in a portable form and resolved against destination taxonomy records; raw source database IDs are not portable.
- Version 1 does not define article tags. The current content model exposes article categories but no tag relationship/table or tag metadata field. Do not invent tag support in the transfer format unless a real CMS tag model is implemented separately.

## Import transaction contract

The importer validates and normalizes the entire file in memory first. It then performs the content replacement through the existing content repository's guarded update path, with the current source hash as the concurrency precondition. All SQL changes and private JSON source changes must either complete together or be restored to the prior state. No uploaded file bytes are persisted as an import artifact.

The importer must never change global navigation, header, footer, theme settings, or other content items.

## Compatibility policy

Version 1 is strict: unsupported format identifiers, versions, top-level keys, content types, and unknown type-specific fields are rejected rather than silently ignored. A future incompatible schema requires a new integer `format_version` and an explicit migration/compatibility implementation.


## Source export builder

The source-side builder in `app/content_transfer_export.php` is `cms_content_transfer_build_envelope(PDO $pdo, array $repositoryItem, ?DateTimeImmutable $exportedAt = null)`. Its input must be a content item already loaded and integrity-checked by the content repository. It returns the complete, pretty-printed UTF-8 JSON string in memory; it does not write a file or modify SQL, private JSON, media records, or source content.

The builder:
- maps only the documented metadata fields and preserves null/empty SEO semantics;
- exports article categories as exact `name`, `slug`, and `description` descriptors in deterministic category-ID order;
- converts the stored UTC article publication time to an explicit ISO 8601 UTC timestamp without changing publication status;
- preserves the complete source document, replacing only supported structured media references with portable SHA-256 descriptors;
- renders the body-only HTML review snapshot from the original document, but substitutes `/__kaveh-transfer-media/<sha256>` placeholders for structured media URLs so source-local paths do not leak into the export; template-injected site scripts are excluded from this snapshot;
- validates the completed JSON with the same strict v1 validator before returning it.

A source record or rendered output that cannot be represented without data loss is rejected with a stable error code and exact JSON path. Export errors have a separate Persian copyable report and explicitly state that site content was not changed.
