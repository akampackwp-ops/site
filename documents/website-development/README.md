# Website development and technical rules

This directory contains website implementation and governance documentation, including WordPress, database structure and SQL snapshot audits, multilingual routing, performance, security, deployment, and site change controls.

- `knowledge/`: technical website and IT governance records
- `sql/`: retained SQL snapshot used for the ongoing audit
- `sql-audit/`: findings from the SQL review

The live website is not modified by this documentation work.


## SQL snapshot audit

The review of the historical SQL snapshot is complete at the non-sensitive structural/content level. The raw file is retained privately at `sql/h280103_new.sql`; its blob SHA is `16a921782ee67c1b4d029b0bce2f9ceb417bdc2f`.

Detailed findings are in `sql-audit/`:

- `01-sql-snapshot-scope.md` through `10-security-and-data-minimization.md`: scope, schema, content model, taxonomy, media, builder/plugin dependencies, UI, multilingual routing, migration protection and security.
- `11-postmeta-key-map.md` through `18-slider-revolution-audit.md`: verified postmeta, taxonomy, media, counts, options, legacy content, navigation and slider findings.
- `19-postmeta-and-elementor-structure.md`: page-builder metadata and JSON structure.
- `20-taxonomy-relationship-integrity.md`: term relationships, counts and orphan references.
- `21-media-reference-integrity.md`: attachment metadata and image references.
- `22-active-plugin-and-theme-snapshot.md`: theme and plugin names recorded in the historical snapshot.

The live database, physical uploads backup and live sitemap/Search Console comparison are separate outstanding inputs; they are not unresolved parsing tasks in this SQL snapshot review.
