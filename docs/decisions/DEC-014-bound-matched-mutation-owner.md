# DEC-014 — Bound Matched-Mutation Owner and the Stable php-persistence 1.2 Floor

- **Decision ID:** `DEC-014`
- **Status:** `ACTIVE`
- **Date:** `2026-12-12`
- **Decision Authority:** Owner direction «يلا اعتمد» after Lead R2, recorded in [OWNER GO](https://github.com/Maatify-ltd/php-language-core/pull/9#issuecomment-7656274945) (Direction A of the Persistence integration contract). It authorizes implementation on #1 / PR #9 only, not merge, tag or release.
- **Scope / Concern:** The eight matched updates (`setActive`, `updateName`, `updateCode`, `clearFallbackLanguage`, the fallback write of `linkFallbackUnlessCycle`, `updateDirection`, `updateIcon`, `updateSortOrder`), their connection/session obligations, failure mapping, retirement and the dependency floor.
- **Canonical Contract / Current Owner:** `src/Repository/Pdo/LanguageCoreMatchedMutations.php`, `PdoMatchedUpdate.php`, the Package Reference (Failure Handling, Connection Qualification), `composer.json`.
- **Supersedes:** DEC-011
- **Superseded By:** None

## Context

`PdoStatements::update()` ran an UPDATE and, on a zero row count, a separate existence read: a concurrent insert between them produced a false success (F07). Stable `maatify/php-persistence` 1.2.0 (`v1.2.0@2b8c10cd4d969d104c424d87b6f5a9cb4425285c`) publishes the bound matched-mutation family, which settles a locking lookup and a single UPDATE in the shared library.

## Decision

1. Both manifests require `^1.2`. Each qualified connection has one shared `PdoMatchedMutationOwner::guardedNonStrictIdentity($pdo)` (`LanguageCoreMatchedMutations::for($pdo)->owner()`), used by both repositories and by the Host's Professional composition; reusable plans use the unsigned INT domain; every update is a fresh `runByIntegerLookup()`.
2. The Host's connection must satisfy the published eligibility contract: an exact non-persistent `PDO` or `Pdo\Mysql` with the default statement class, multi-statements disabled at construction, and a stable session without raw aliases. Native prepares, buffering and the PDO error mode are not restricted and no setting is changed automatically.
3. Raw caller-owned transactions are no longer joined by the matched updates. A business unit that groups writes opens the shared owner's root (`newTransaction()`); a raw transaction is refused with `InvalidTransactionConfigurationException` before any write. This is an explicit integration-contract change, not drop-in compatibility.
4. A missing target is decided by the settled locking lookup: no UPDATE, no gap lock held after it. `true` means matched (also no-op), `false` means proven absent, also for an identity outside unsigned INT.
5. Failures keep the genuine first `Throwable` (a `PDOException` in exception mode); a library-detected or driver-returned failure of the persistence engine becomes `LanguageStorageException` whose previous cause is the real `MatchedMutationExecutionException` (no `PDOException` is invented). A duplicate code is `LanguageAlreadyExistsException` only when `failureOf()` verifies it for the intended UPDATE.
6. The fallback link holds the named lock in a resource scope (subordinate inside a root): acquisition and release are trusted Host work, the release runs once on success or once on the persistence library's qualified cleanup (the update's own first failure with a confirmed rollback and idle end), the connection is retired after any failure of the scope, and a failure of trusted work (for example a lock wait timeout) leaves no release, rollback or reuse. The receipt of the failed update is exposed by `LanguageCoreMatchedMutations::lastFailureSettlement()`.

## Consequences

- F07 is closed by construction for these eight paths; evidence is the real-database suite on MariaDB and MySQL.
- Consumers need the connection qualification above and, for a grouped business unit, the root composition. Basic use needs no wiring.
- Persistence is unchanged; no new upstream work is requested. This decision does not authorize merge, tag, release or publication.
