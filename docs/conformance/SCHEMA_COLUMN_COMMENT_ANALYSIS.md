# Analysis: the `language_id` column comment says "exactly one settings row per language" (issue #1106, phase B)

Status: **analysis only, nothing here is executed.** The schema file, every Host SQL copy and every Host test are unchanged by this pull request. **Owner decision, 2026-11-20 (recorded on #1106): option C, defer the correction to W7.** The closing criterion at W7 is option A (or another documented Owner decision); option B is rejected; the executed migration `20261117_000001` is not edited. Register row 38 keeps the item open (GAP).

## 1. The defect

`schema/schema.language_core.sql` stores this column comment on `maa_language_core_language_settings.language_id`:

> `Owning language (maa_language_core_languages.id); exactly one settings row per language`

It is wrong for the same reason the two documents were (fixed in phase A): `UNIQUE (language_id)` forbids a second settings row, it does not require a first one. The code treats the row as optional (`LEFT JOIN` in `LanguageDirectorySql` and `PdoLanguageContextQuery`, `LanguageDirectoryEntryDTO::hasSettings()`), and `DocumentationConsistencyTest` now guards that the code still does. The comment is data in `information_schema.COLUMNS.COLUMN_COMMENT`, so unlike a document it is part of the schema a database carries. Impact is the same as for the documents: a misleading contract statement, no data or runtime effect.

## 2. Inventory (`git grep -n 'exactly one settings row per language'`, taken at the head of this branch)

The phrase occurs 11 times in 11 files: the package schema and **10 Host files** (the issue brief said 12; the count is 10, one of them with two occurrences, one of those being prose).

| # | File | Kind | Stored in a database as `COLUMN_COMMENT`? |
|---|---|---|---|
| 1 | `Modules/LanguageCore/schema/schema.language_core.sql:97` | Package schema (canonical), DDL | yes, on install |
| 2 | `database/a001.languages.sql:97` | Deployment projection, a **byte-identical** copy of 1 (also carries the header prose of 1) | yes |
| 3 | `Modules/ExamplePlatform/database/01.schema_v2.sql:108` | embedded copy (`CREATE TABLE IF NOT EXISTS`) | yes |
| 4 | `database/c002.ar_platform.sql:108` | embedded copy | yes |
| 5 | `Modules/currency/schema.sql:80` | embedded copy | yes |
| 6 | `database/a003.currencies.sql:80` | embedded copy | yes |
| 7 | `database/-000.consumer_hostsphere_main_db.sql:1538` | main dump (a `mysqldump`-style snapshot) | yes |
| 8 | `database/final/consumer_host_sys.sql:1772` | final dump (snapshot) | yes |
| 9 | `tests/user/Fixtures/consumer_hostsphere_online_schema_2026_07_14.sql:1627` | online snapshot of 2026-07-14, a fixture | yes |
| 10 | `tests/user/Fixtures/ci_schema.sql:2147` | CI schema, a fixture | yes |
| 11 | `database/migrations/20261117_000001_language_core_tables_to_maa_language_core_namespace.sql:96` | **executed-once migration**, DDL (`MODIFY COLUMN ... COMMENT`) | yes, it writes it |
| 11b | same file, line 25 | header prose, no effect on any database | no |

Related wording that is not the exact phrase: the package schema header (line 16, "one settings row per language (`language_id` is unique ...)", a SQL comment that no database stores, also present in `database/a001.languages.sql` because of the byte-identity), and test prose in `LanguageCoreTablesToMaaNamespaceMigrationIntegrationTest.php:136`, `LanguageManagementServiceIntegrationTest.php:179` and the DocBlock of `PdoLanguageSettingsRepositoryIntegrationTest.php:16`. The tests use it in the sense "uniqueness is enforced", which is true; they do not depend on the comment text.

Classes: template/projection (2), embedded module copies (3 to 6), dumps and snapshots (7 to 9), fixture (10), executed-once migration (11).

## 3. What a change to the comment in the package file alone breaks

All three are Host integration tests that need a database (opt-in through `ADR001_IT_*`, required in CI); this was established by reading the sources, not by running them (no database is available in the preparation environment).

- `LanguageCoreHostSchemaAssetsIntegrationTest::testTheLanguageCoreStructureOfEveryHostAssetEqualsAFreshPackageInstall` (9 data sets: rows 2 to 10). It compares `I18nSchemaFingerprint` of a fresh install of the package file with the structure each Host asset produces; the fingerprint includes `COLUMN_COMMENT` (`tests/user/Support/I18n/I18nSchemaFingerprint.php`). Every asset would then differ.
- `LanguageCoreHostSchemaAssetsIntegrationTest::testTheDeploymentProjectionIsByteIdenticalToThePackageSchema`: `database/a001.languages.sql` must equal the package file byte for byte.
- `LanguageCoreTablesToMaaNamespaceMigrationIntegrationTest::testMigratedStructureOfTheTwoTablesIsIdenticalToAFreshInstallOfThePackageSchema`: the migration writes the old comment, a fresh install the new one.

Package-side tests do not depend on the comment text (a search for `Owning language` outside `.sql` finds nothing); `LanguageCoreSchemaContractTest` (Host) and the package schema-contract tests check only that a comment exists on every column, which Package Building §6 requires ("meaningful COMMENTs on columns", line 415 of the pinned standard).

**Issue #965** (the pre-production Git/database difference gate) is a documentation task: it asks for a runbook in `DEPLOYMENT.md`, not a script. No tracked script compares comments (a search for schema-diff or pre-deploy scripts finds none), so nothing automated would flag a drift beyond the three tests above; the runbook's manual comparison of `SHOW CREATE TABLE` would show it.

## 4. Would the production comment differ from a fresh install, and is a migration needed?

- The repository does not know what production holds: `DEPLOYMENT.md` states that migration `20261117_000001` "has not been run against the production database from this repository". Whether it has run is a deployment fact outside the code. There is no migration ledger table in the repository.
- If it ran, production carries the old comment; a fresh install after a package-file change would carry the new one. That is a **drift of a comment only** (no structural effect), but the Host tests above exist to forbid even that.
- A migrated production database can only be corrected by a **new** migration: `ALTER TABLE maa_language_core_language_settings MODIFY COLUMN language_id INT UNSIGNED NOT NULL COMMENT '...'` (the column definition has to be restated in full), with a rollback file and a test chained after the 20261117 migration. A comment change is metadata-only in MariaDB/MySQL (expected, **not measured here**) and needs `ALTER` on the table. The lock behaviour was **not measured**: an `ALTER` on a table in use can wait for a metadata lock until every open transaction on that table has ended, and while it waits it can block the statements queued behind it. This must be verified on a comparable environment (the actual MariaDB/MySQL version, the deployment window, and a chosen `lock_wait_timeout`) before any production run.
- **Editing `20261117_000001` itself is not acceptable.** An already-applied migration is not re-run, so the edit would change nothing on a database that has it, and would make the file disagree with what it executed. No evidence in the repository supports an exception.
- The dumps and snapshots (rows 7 to 9) are records of a database at a date. Rewriting them would make them stop being what they were taken from; `consumer_host_sys.sql` and `-000...` are also loaded by the same test as installable assets, so they must keep equalling a fresh install: both claims cannot hold after the package file changes unless the snapshot is edited or the test is relaxed.

## 5. Options

| Option | What changes | Cost and risk |
|---|---|---|
| **A. Change everywhere** | Package file, a001 (verbatim copy), 4 embedded copies, 3 dumps/snapshots, the CI schema, a new `ALTER ... MODIFY COMMENT` migration with rollback and a chained migration test; migration 20261117 keeps its old comment and the test chains the new migration after it | ~11 SQL edits plus 1 migration plus 1 rollback plus test changes; **needs a full Host gate (`composer check:all`)**; the migration needs a production run order (DBA/ALTER rights, a coordinated step) for a comment; the dumps stop being faithful snapshots |
| **B. Package file only, document the difference** | Package file (+ a001 by byte-identity) get the correct comment; the other copies keep the old one; the three Host tests get a documented, narrow comment-normalisation or an allow-list | Weakens the proof that every Host copy equals a fresh install (register row 13), which exists to catch real drift; the exception has to live in the Host tests and be removed later; production keeps the old comment forever |
| **C. Defer to W7** | Nothing now; the wrong comment stays open (register row 38); fixed in the extracted repository together with the Host switch | No change risk now (no file changes); the schema carries a misleading comment into the first release if W7 is skipped. For a pre-stable package a corrected comment before the first stable release is still possible, because the package file is canonical |

## 6. Recommendation (adopted by the Owner on 2026-11-20: option C, with option A as the W7 closing criterion)

**Option C now, then A if the Owner wants the comment fixed before the Host switch, never B.**

Reasons, from the standards and the Host policy:

1. Package Building §6 requires a *meaningful* comment on every column; it does not fix its wording, so the wrong sentence is a quality defect, not a contract violation, and is already neutralised where people read it (DATABASE.md and the Package Reference now say "at most one"; the schema file wins "on any disagreement" per DATABASE.md, so a reader who reaches the comment gets a statement that contradicts the same document; row 38 records this).
2. Register row 13 and the three Host tests are the Host's proof that its SQL equals the package. Option B removes exactly the proof for the one column whose comment is wrong, to save a migration; the standard reason to keep that proof (a drifted copy is how a Host and a package diverge unnoticed) applies in full.
3. Option A is the only complete fix, but it is a Host change (10 existing SQL files, a new migration and rollback, tests) and a deployment step, for a comment; the same Host policy that required `20261117` to be a separate, coordinated migration applies. It is best done once, in one pull request on its own, after the Owner decides, not folded into a documentation change.
4. Reading the code found no runtime or data risk from the wrong sentence itself (the DDL structure, unique key and foreign key are correct and unchanged); this is a reading, not a measurement.

Estimated size of A: one migration and its rollback (new files), edits to 10 SQL files (11 lines, the 11th being prose), one new chained assertion in `LanguageCoreTablesToMaaNamespaceMigrationIntegrationTest` (or a new test class), `DEPLOYMENT.md` (a short example), and a full `composer check:all` on the pushed head. The size and risk are estimates, not guarantees: the structural risk is expected to be low (a comment only, not measured) and the process risk is expected to be medium (a production `ALTER` whose lock behaviour is unmeasured and whose run state is unknown to the repository).

## 7. Limits of this analysis

- Every operational statement in this file (lock behaviour, ALTER cost, risk levels, sizes) is an estimate from reading sources and the standard, not a measurement.
- Not executed: no database was available, so the three failing tests of section 3 and the ALTER's lock behaviour are derived from reading the sources and the standard, not from a run.
- Production's current comment is unknown to the repository.
- The inventory is the exact phrase; a paraphrase elsewhere would not be found by it.
