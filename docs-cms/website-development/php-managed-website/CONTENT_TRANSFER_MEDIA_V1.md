# Portable Media Identity for Content Transfer — Version 1

## Scope

This document defines how page/article transfer files identify media independently of an installation's database IDs, public IDs, base URL, and stored filename. Stage 12 implements the read-only source-side descriptor builder. Full file/envelope download and Import are separate later stages.

## Findings from the current implementation

- Media records are stored in `media_items`; current repository lookup is `cms_media_repository_find(PDO, public_id)`.
- The current upload path stores a public filename and records `mime_type` and `file_size`.
- The media repository resolves a record's stored file through `cms_media_resolve_stored_file()`, which checks approved storage roots and rejects symlinks.
- `cms_media_public_url()` derives a URL from the destination installation's `CMS_BASE_PATH`; that URL is not portable.
- Legacy media import paths can store SHA-256 as `stored_name`, but ordinary uploaded media use a filename. Therefore `stored_name` is not a stable digest field and must not be interpreted as one.
- The media table has no dedicated SHA-256 field or indexed digest lookup. Searching every same-size/same-MIME file and hashing it during every content import would have unbounded work as the library grows.

## Transfer descriptor

Every referenced image or video is represented by a strict descriptor:

- `sha256`: lowercase 64-character SHA-256 of the exact media bytes.
- `mime_type`: exact verified MIME type; v1 allows JPEG, PNG, WebP, MP4, and WebM.
- `byte_size`: positive integer matching the file's actual size.
- `filename`: original display filename only; never used as a path or identity.
- `alt_text`: accessible text associated with the media reference.
- `role`: one of `featured_image`, `section_image`, `video`, or `video_poster`.

The descriptor must not contain source database IDs, public IDs, source URLs, storage paths, or installation identifiers. The source URL is used only by the source-side exporter to locate the already-registered local media row; it is never emitted in the descriptor and never fetched.

## Source-side export verification

Implemented in `app/media_repository.php`, `app/content_transfer.php`, and `app/content_transfer_export.php`:

- `cms_media_repository_export_transfer_media_row()` verifies a raw media row without calling `cms_media_repository_publicize_item()`. This is important because publicizing legacy files can migrate them; export must remain read-only.
- `cms_media_repository_export_transfer_media()` resolves featured-image references by local `public_id`.
- `cms_media_repository_export_transfer_media_from_url()` accepts only local `/media/<stored_name>` and `/media.php?id=<public_id>` references already registered in this installation. Remote absolute URLs and unregistered paths fail closed.
- `cms_content_transfer_export_document()` copies the document and replaces the featured-image and builder-section media references with descriptors. It preserves unrelated fields and the raw HTML string.

The verification sequence is:

1. Resolve the media record by its local public ID using the media repository.
2. Resolve its stored file using `cms_media_resolve_stored_file()`; do not concatenate user-controlled paths.
3. Open and inspect the resolved regular file; verify actual byte size and MIME against the media row.
4. Calculate SHA-256 from the exact file bytes.
5. Emit only the portable descriptor. If any check fails, reject the entire export with the precise content JSON path.
6. Never silently omit a missing image/video and never substitute a different media item.

## Destination-side resolution

The destination must match all three identity fields: SHA-256, MIME type, and byte size. Filename and alt text are not identity fields.

A media item is a match only after its current file has been independently resolved and re-verified. A database row whose metadata claims a digest is insufficient if the underlying file no longer matches.

### Required indexed digest

Add a nullable `content_sha256 CHAR(64)` field with a non-unique lookup index to `media_items` in a forward migration. It is an index, not a trusted proof: every match is re-hashed before use.

- New uploads calculate SHA-256 from the verified staging file and store it with the media row.
- Existing records are backfilled in bounded batches through the existing media maintenance/scanning pattern; the process must verify regular-file identity, MIME, and byte size before writing the digest.
- A missing or unreadable legacy file remains unresolved; it is not assigned a digest.
- Duplicate bytes are allowed; therefore the digest index must not be unique.
- When resolving, query by digest, then filter by exact MIME and size, then verify the physical file hash. Zero matches means `media.not_found`; multiple verified matches are equivalent only if their bytes match, and the resolver must select a deterministic existing media record without creating or copying a duplicate.
- The resolver must have bounded database work and must not scan the public media directory or hash the entire library per import.

Custom HTML sections are preserved byte-for-byte. Because rewriting URLs inside user HTML would violate that guarantee, HTML sections containing embedded media elements (`img`, `video`, `audio`, `source`, `picture`, SVG `image`, or `iframe`) or CSS `url(...)` references are rejected with `media.html_embedded_unsupported`; users must place transferable media in supported builder media fields instead.

## Import behavior

- Resolve every media descriptor before any content write begins.
- Replace source media identifiers/URLs in the in-memory document with the resolved destination media identifiers/URLs only after every descriptor has a unique, verified destination match.
- Preserve alt text from the transfer descriptor as part of the imported content reference; do not overwrite the destination media library's global alt text.
- If any one descriptor is missing, mismatched, unreadable, or ambiguous, reject the whole import. Do not write content metadata, SQL relations, or private JSON.
- Import never uploads, copies, moves, renames, or deletes media files. Media must already exist in the destination library.
- No import file, descriptor, or temporary copy is persisted.

## Limits and safety

- Media descriptors are bounded by the overall 5 MiB transfer JSON limit and the existing content node/depth limits.
- SHA-256 must match `[a-f0-9]{64}`.
- MIME must be one of the explicit v1 allowlist values.
- Byte size must be a positive integer no greater than the existing media type-specific upload limit (10 MiB for images; 100 MiB for video).
- Never fetch a remote source URL during import; this avoids SSRF and hidden network dependencies.
- Errors use stable codes and exact JSON paths, including `media.not_found`, `media.digest_mismatch`, `media.mime_mismatch`, `media.size_mismatch`, and `media.ambiguous`.

## Test requirements

- Same bytes under different filenames resolve successfully.
- Same filename with different bytes does not resolve.
- Same digest but mismatched MIME or size is rejected.
- Corrupt or missing physical files are not accepted based on database metadata.
- Symlinked files and path traversal are rejected.
- A missing item among several descriptors rejects the entire operation.
- Legacy media with no digest remains unresolved until safely backfilled.
- Resolver work remains bounded and uses the digest index.
- Export emits no source public ID, source URL, or source storage path.

## Explicit non-goals

- Automatically importing media files from the transfer file.
- Downloading media from source URLs.
- Rewriting or sanitizing user HTML as a side effect of media resolution.
- Deleting or changing destination media library entries.


## Portable HTML snapshot references

The rendered `content.html` snapshot is produced from the source document before transfer, but structured section media URLs are replaced in that snapshot with local-looking, non-fetchable review placeholders of the form `/__kaveh-transfer-media/<sha256>`. The actual media identity and metadata live only in the corresponding structured document descriptor. These placeholders are not source URLs, destination URLs, or import instructions; the importer must resolve the descriptor and restore the destination's own URL.

The export builder does not rewrite user-authored HTML. If an HTML section embeds media, the entire export is rejected with the exact section HTML path rather than leaking source URLs or modifying the HTML.
