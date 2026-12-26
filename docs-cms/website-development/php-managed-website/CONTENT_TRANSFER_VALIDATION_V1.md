# Kaveh Content Transfer — Validation and Error Contract v1

This document defines the strict validation sequence and user-facing error report for both page and article imports. It supplements the envelope and type-specific schemas; it does not claim that the import/export feature is implemented.

## Validation sequence — no writes before completion

1. **Input boundary:** accept one uploaded JSON file in memory only. Reject an absent upload, upload error, non-regular input, empty file, or file larger than 5,242,880 bytes. Do not copy it to public/private storage, create an archive, or insert its bytes into SQL.
2. **Encoding and syntax:** require valid UTF-8 and a single valid JSON value. Reject malformed JSON, trailing non-whitespace data, invalid escape sequences, invalid UTF-8, and a root value other than an object. Decode with a maximum nesting depth of 32 and exceptions enabled.
3. **Envelope:** require exactly `format`, `format_version`, `content_type`, `exported_at`, and `content`. Reject missing and unknown keys. Require exact format string, integer version 1 (not string or float), content type `page` or `article` matching the destination, a valid ISO 8601 timestamp with an explicit offset, and a non-empty object for `content`.
4. **Resource limits:** enforce at most 100,000 JSON value nodes, nesting depth at most 32, no non-finite numbers, valid UTF-8 strings, and no individual string larger than 5,242,880 bytes. Enforce the CMS's 5,242,880-byte JSON document limit. Reject over-limit input; do not truncate or normalize it.
5. **Type-specific schema:** validate exact allowed keys and required keys for the selected page/article schema. Enforce metadata field limits, section count (maximum 50), supported section types and fields, HTML section source (non-empty, valid UTF-8, maximum 1,048,576 bytes), and all nested structures. Ordered arrays must remain JSON arrays; objects must not be accepted in place of arrays or vice versa.
6. **Cross-field and semantic checks:** validate slug and robots values; reject taxonomy fields on pages; validate article category descriptor uniqueness and destination resolution; validate media descriptors against destination records; verify HTML/document consistency and the declared HTML edit mode; reject unsupported tag fields and installation-specific paths/identifiers.
7. **Destination preconditions:** confirm the selected target still exists, is the same content type, is editable, and its current source hash equals the hash captured when the import dialog was opened. Validate all referenced destination records before entering the write transaction.
8. **Commit:** only after every preceding step succeeds may the importer call a dedicated guarded repository operation. SQL metadata/category updates and private JSON source replacement must be atomic or rollback to their exact prior state. If any part fails, return failure and preserve the previous content and relationships.

No validator may silently discard unknown keys, trim or rewrite HTML, reorder sections, coerce types, invent category mappings, or silently clear missing media references.

## Error paths and codes

Every validation failure must have:
- a stable machine-readable `code`;
- a JSON `path` beginning at the envelope root (for example `content.document.sections[2].html`); use `$` for a whole-file error;
- a concise Persian `message` explaining what is wrong;
- a Persian `action` explaining how to fix or investigate it.

Use these code families (the implementation may add more specific suffixes without changing the meanings):

| Code | Meaning |
|---|---|
| `upload.missing`, `upload.read_failed`, `upload.too_large` | Input cannot safely be read or exceeds the file limit |
| `json.invalid_utf8`, `json.malformed`, `json.root_type`, `json.depth_limit`, `json.node_limit` | Encoding, syntax, root, or structural resource limit failure |
| `envelope.missing_key`, `envelope.unknown_key`, `envelope.format`, `envelope.version`, `envelope.content_type`, `envelope.timestamp` | Outer format contract failure |
| `schema.required`, `schema.unknown_key`, `schema.type`, `schema.limit`, `schema.unsupported_value` | Type-specific field or value failure |
| `html.document_mismatch`, `html.conversion_unsupported`, `html.invalid_source` | HTML cannot safely map to the canonical document |
| `category.not_found`, `category.ambiguous`, `category.duplicate`, `category.conflict` | Article category cannot be resolved exactly |
| `media.not_found`, `media.ambiguous`, `media.type_mismatch`, `media.digest_mismatch` | Destination media cannot be resolved exactly |
| `target.not_found`, `target.type_mismatch`, `target.not_editable`, `target.concurrent_change` | Destination item precondition failed |
| `import.transaction_failed` | Atomic repository update failed and was rolled back |

For an error inside an array, include the zero-based index, e.g. `content.categories[1].slug`. Do not use vague paths such as `content` when the exact field is known.

## Copyable Persian report

The import UI must show one compact report that can be copied as text. It must not include the entire uploaded document, secrets, private filesystem paths, SQL, stack traces, or server configuration.

Suggested report shape:

```text
درون‌ریزی انجام نشد؛ محتوای قبلی بدون تغییر باقی ماند.

کد خطا: category.not_found
مسیر فایل: content.categories[1].slug
شرح: دسته‌بندی مقاله در سایت مقصد پیدا نشد.
اقدام پیشنهادی: دسته‌بندی متناظر را در سایت مقصد ایجاد کنید و فایل را دوباره درون‌ریزی کنید.

شناسه محتوا: [شناسه عمومی مقصد]
نوع محتوا: article
```

The target public identifier may be shown only when already visible to the authenticated editor. Never expose a private JSON path or internal database ID. For whole-file errors use `مسیر فایل: $`.

If multiple independent validation errors are found, return a bounded list in deterministic document order (maximum 100 displayed errors), plus a count of additional errors. Do not write anything when any error exists. Do not stop at the first error if safely collecting more errors is possible without expensive processing or weakening validation.

## Success and failure guarantees

- A rejected file never changes the selected content, categories, media records, other content, or global site data.
- A successful import replaces only the selected item's explicitly transferable fields.
- The uploaded file and error report are not retained by the CMS after the response/session ends.
- The original file remains the user's external backup; no second CMS-side backup is created.
- Error details are safe, actionable, Persian, and suitable for copying into ChatGPT.
- Implementation must add tests for each error family, boundary values (limit and limit + 1), malformed JSON, wrong root types, unknown keys, nested arrays/objects, category/media resolution, stale hashes, and rollback after simulated repository failure.
