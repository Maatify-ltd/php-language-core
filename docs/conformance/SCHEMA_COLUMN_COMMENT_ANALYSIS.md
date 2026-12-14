# Analysis: optional settings and the language_id column comment

Status: analysis only. The schema comment remains an open concern in [issue #4](https://github.com/Maatify-ltd/php-language-core/issues/4). No schema or database is changed by this document.

## Package fact

`schema/schema.language_core.sql` describes `maa_language_core_language_settings.language_id` as:

> `Owning language (maa_language_core_languages.id); exactly one settings row per language`

The unique key guarantees **at most one** settings row. It does not require a row. The read contracts deliberately support a language without settings through a LEFT JOIN and `LanguageDirectoryEntryDTO::hasSettings()`. The comment is therefore misleading; the table structure and runtime behavior do not depend on its wording.

The comment is stored in `information_schema.COLUMNS.COLUMN_COMMENT`. Correcting it changes schema metadata, even though it changes neither data nor constraint behavior.

## Consumer integration boundary

Consumer applications may carry deployment projections, embedded schema copies, snapshots, fixtures and previously executed migrations. A prior integration assessment identified ten such external files. Their identities and evidence remain private; they are not part of this library's public source or dependency boundary.

A consumer may compare those assets with a fresh package schema, including column comments. A package-only edit can therefore require a coordinated consumer update. Previously executed migrations must not be rewritten, and historical snapshots must not silently be presented as current installable schemas.

## Existing decision and alternatives

The Owner's recorded decision of 2026-11-20 deferred the correction to the consumer upgrade boundary (option C), with a coordinated correction (option A) as the closing criterion. The package-only exception (option B) was rejected. That decision remains binding until an explicit supersession; independent repository creation does not silently replace it.

| Option | Meaning | Consequence |
|---|---|---|
| A — Coordinated correction | Correct the package schema and applicable consumer schema assets; add a new consumer migration/rollback and verify the chain after its existing migration | Requires consumer-owned verification and a separately authorized deployment step |
| B — Package-only exception | Correct the package while normalizing or allowlisting the consumer comment mismatch | Weakens schema-equivalence evidence; rejected by the existing decision |
| C — Defer to the upgrade boundary | Keep the issue open until sequencing is explicitly settled | Preserves existing consumers; first-release qualification must resolve the timing |

## Work required before closing

1. Settle package-release and consumer-upgrade sequencing in issue #4 through the applicable decision process.
2. Correct the canonical package comment under that decision and test fresh installation on both supported engines.
3. Keep consumer migrations, rollback, schema copies and deployment ownership outside this repository; qualify their update when a consumer adopts the release.
4. Reconcile the Package Reference, Database document and conformance register with the accepted result.

No live database has been inspected or changed for this analysis. Locking cost, migration runtime and operational state are not measured here. A documentation correction is not permission to execute an ALTER or modify consumer data.
