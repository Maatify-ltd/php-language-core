# Analysis: optional settings and the language_id column comment

Status: resolved for package development under [issue #4](https://github.com/Maatify-ltd/php-language-core/issues/4). The canonical package schema is corrected; consumer adoption remains a separate obligation (see below). No live database is changed by this repository.

## Package fact

`UNIQUE (language_id)` on `maa_language_core_language_settings` guarantees **at most one** settings row per language. It does not require a row. The read contracts deliberately support a language without settings through a LEFT JOIN and `LanguageDirectoryEntryDTO::hasSettings()`.

The canonical schema `schema/schema.language_core.sql` previously described the column as `exactly one settings row per language`, which was misleading. It now reads:

> `Owning language (maa_language_core_languages.id); at most one settings row per language`

The schema header states the same rule. The correction changes only the wording of a header comment and of one column `COMMENT`; no column type, nullability, default, key, index, foreign key, engine, data or runtime behavior changes. `SchemaFileContractTest` pins the wording in the file and `SchemaAppliedToDatabaseIntegrationTest` pins the installed `information_schema.COLUMNS.COLUMN_COMMENT` on MariaDB and MySQL.

## Consumer integration boundary

Consumer applications may carry deployment projections, embedded schema copies, snapshots, fixtures and previously executed migrations. A prior integration assessment identified ten such external files. Their identities and evidence remain private; they are not part of this library's public source or dependency boundary.

A consumer may compare those assets with a fresh package schema, including column comments. Previously executed migrations must not be rewritten, and historical snapshots must not silently be presented as current installable schemas.

## Decision history

| Option | Meaning |
|---|---|
| A — Coordinated correction | Correct the package schema and applicable consumer schema assets; add a new consumer migration/rollback and verify the chain after its existing migration |
| B — Package-only exception | Correct the package while normalizing or allowlisting the consumer comment mismatch |
| C — Defer to the upgrade boundary | Keep the package uncorrected until sequencing is settled |

- **2026-11-20 (Owner):** defer to the consumer upgrade boundary (C), with a coordinated correction (A) as the closing criterion. Option B rejected because it weakens consumer schema-equivalence evidence.
- **2026-12-14 (Owner, issue #4):** the 2026-11-20 decision is superseded **in timing only**. The unpublished package corrects its canonical schema now, so the first release ships the correct comment. Option B remains rejected: no consumer discrepancy is normalized or allowlisted, and no permanent package-only exception exists.

## Consumer adoption obligation

Existing consumer snapshots and databases are left untouched until a separately authorized consumer adoption of an accepted published release. At that adoption, the consumer identifies its applicable current schema assets, provides a new forward/rollback migration if its installed metadata requires one, preserves executed migrations and historical snapshots, and verifies its migrated schema against the adopted canonical artifact. Consumer verification and deployment remain consumer-owned. Closing issue #4 records the package correction; it does not claim that any consumer adoption has occurred.

A documentation or schema-file correction is not permission to execute an `ALTER` or modify consumer data.
