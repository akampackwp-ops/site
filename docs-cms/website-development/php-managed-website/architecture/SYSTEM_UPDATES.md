# Kaveh System Updates

## Purpose

The Settings > System Updates tab creates and imports code-only Kaveh release packages. Each installation keeps its own version state in private storage; creating or importing a release does not synchronize content or site settings between installations.

## Release package

A release ZIP contains:

- manifest.json with schema version, product identifier, release ID/name, creation time, base version, SHA-256 file hashes, and an explicit deleted-file list.
- files/ containing only approved runtime code and package metadata.

The package inventory is an explicit allowlist, not a recursive copy of the installation. It includes the CMS runtime directories (admin, api, app, assets, bin, cloudflare, database, install, modules, seo, and themes when present) plus selected runtime entrypoints and the root .htaccess routing rules. Per-install .user.ini PHP runtime settings are excluded.

Runtime module.json / theme.json manifests and *.schema.json contract files are included because the CMS needs them to load modules and validate payloads. These are package metadata/contracts, not site content. Module runtime prompt text under prompts/ is included. Site-specific knowledge files are excluded.

## Never packaged

The updater does not package or replace:

- config.php, database credentials, encryption keys, API keys, OAuth tokens, or other secrets;
- private storage, JSON content/settings, queues, orders, reports, user data, and site-specific module storage;
- media/, uploaded files, generated/published output, images, SVGs, fonts, and other binary assets;
- test fixtures, test directories, docs, brand reference content, per-install .user.ini settings, and local operational artifacts.

The current allowlist also excludes JSON files other than module/theme manifests and JSON schema contracts. It does not include arbitrary JSON files.

## Import safety

Before import, the package is checked for:

- ZIP integrity and the exact Kaveh product/schema identifiers;
- exact `base_version` compatibility with the destination's currently installed version; incremental packages cannot be replayed or skipped across a different base version;
- safe relative paths, allowlisted destinations, duplicate/unknown entries, file count and expanded-size limits;
- SHA-256 equality for every file;
- an explicit list of deleted code paths.

The importer stages files in private storage, snapshots the existing managed code into a private rollback directory, then applies the package. Only paths explicitly listed in deleted_files are removed. A target-only code file not named in that list is preserved. Site JSON, media, configuration, users, database rows, and secrets are outside the managed path set.

If applying the package fails during a normal PHP request, the importer attempts to restore the previous managed code inventory and installation metadata. The rollback snapshot remains in private storage.

Before the first managed code file is replaced or deleted, the importer writes a private recovery journal containing the canonical application root, the prior managed-file inventory (including sizes and SHA-256 hashes), the rollback directory identifier, and snapshots of the version/baseline metadata. The journal is written only after the rollback copy has been created. On the next import request, the importer checks for this journal before validating or applying the new package. If a previous PHP process stopped unexpectedly, it validates the journal and every required backup file, restores the old managed code and metadata, resets OPcache, and removes the journal before proceeding with the new import.

If the journal is malformed, the application root does not match, or any backup file is missing or fails its size/hash check, the new import is stopped and the private recovery data is retained for operator intervention. This recovery runs at the beginning of the next import; it is not a background watchdog and does not itself restart a stopped PHP request.

## Version state

The current release ID, display name, timestamp, and managed-file baseline are stored in the installation's private updates/ directory. The built-in CMS_VERSION constant is only a fallback for installations without a private release state.

Creating a release updates the source installation's displayed version. Importing it updates only the destination installation's displayed version. Other installations remain unchanged until they import a package.

## Migration policy

Database migration files are included as code when they are in approved migration paths. The ZIP importer itself does not execute SQL or directly modify database rows. However, after the new module files and `module.json` manifests are installed, the module manager detects a changed module version during a subsequent CMS boot and invokes that module's declared `update` lifecycle callback with the previous version. That callback may perform controlled, module-owned schema changes through the CMS database connection. Such callbacks must be reviewed, version-aware, and safe to retry after partial failure. The module version ledger advances only after the callback succeeds; a failed callback is logged as a module boot error and retried on a later synchronization. The code package itself remains installed while that module update is pending, but the affected module is excluded from runtime boot and its routes/services are not registered until a later synchronization completes the migration successfully. Operators must resolve the reported migration failure before treating the release as fully activated. Callbacks must never overwrite or purge site-owned content, settings, credentials, or other installation data. SQL files shipped in a package are not executed automatically by the ZIP importer or by the generic module lifecycle unless a module explicitly implements and validates that migration path.

## Operational notes

- ZIP support must be enabled in PHP.
- The upload limit is 50 MB compressed; the package has a bounded expanded size and per-file size.
- Release ZIPs, current version metadata, staging files, and rollback snapshots live under private storage, never under the public document root.
- A release package is an executable code update. Import only packages created by a trusted Kaveh installation and confirm the operation in the admin UI.
