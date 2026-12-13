# DEC-014 — Bound Matched-Mutation Owner and the Stable php-persistence 1.2 Floor

- **Decision ID:** `DEC-014`
- **Status:** `ACTIVE`
- **Date:** `2026-12-12`
- **Decision Authority:** Owner direction «يلا اعتمد» after Lead R2, recorded in [OWNER GO](https://github.com/Maatify-ltd/php-language-core/pull/9#issuecomment-7656274945) (Direction A of the Persistence integration contract). It authorizes implementation on #1 / PR #9 only, not merge, tag or release.
- **Scope / Concern:** The eight matched updates (`setActive`, `updateName`, `updateCode`, `clearFallbackLanguage`, the fallback write of `linkFallbackUnlessCycle`, `updateDirection`, `updateIcon`, `updateSortOrder`), their connection/session obligations, failure mapping, retirement and the dependency floor.
- **Canonical Contract / Current Owner:** `src/Repository/Pdo/LanguageCoreMatchedMutations.php`, `PdoMatchedUpdate.php`, the Package Reference (Failure Handling, Matched updates and connection qualification), `composer.json`.
- **Supersedes:** DEC-011
- **Superseded By:** None

## Context

`PdoStatements::update()` ran an UPDATE and, on a zero row count, a separate existence read: a concurrent insert between them produced a false success (F07). Stable `maatify/php-persistence` 1.2.0 (`v1.2.0@2b8c10cd4d969d104c424d87b6f5a9cb4425285c`) publishes the bound matched-mutation family, which settles a locking lookup and a single UPDATE in the shared library.

## Decision

1. The package's `composer.json` requires `^1.2` (verified through the isolated installed-package harness; no external consumer manifest was changed by this work). Each qualified connection has one shared `PdoMatchedMutationOwner::guardedNonStrictIdentity($pdo)` (`LanguageCoreMatchedMutations::for($pdo)->owner()`), used by both repositories and by the Host's Professional composition; reusable plans use the unsigned INT domain; every update is a fresh `runByIntegerLookup()`.
2. The Host's connection must satisfy the published eligibility contract: an exact non-persistent `PDO` or `Pdo\Mysql` with the default statement class, multi-statements disabled at construction, and a stable session without raw aliases. Native prepares, buffering and the PDO error mode are not restricted and no setting is changed automatically.
3. Raw caller-owned transactions are no longer joined by the matched updates. A business unit that groups writes opens and retains the shared owner's root (`newTransaction()`), runs its own raw work as trusted `hostWork` (the service takes the root's `hostWork` as its optional `$trustedWork` constructor argument, which keeps its rules and pre-reads) and reads the root's settlement on return and on throw: a throw requests the rollback, and only the receipt distinguishes a confirmed end from a connection to stop and reconcile; a raw transaction is refused with `InvalidTransactionConfigurationException` before any write. This is an explicit integration-contract change, not drop-in compatibility.
4. A missing target is decided by the update's settled locking lookup: no UPDATE, no gap lock held after that lookup. `true` means matched (also no-op), `false` means proven absent, also for an identity outside unsigned INT. The fallback link's own separate locking pre-read of a missing language is outside this: inside a root it can hold a gap under REPEATABLE READ until the root ends, and its `false` carries no bound attempt. The package sends no SQL of its own before the library admitted the connection (the database name is read once as trusted work in an admitted scope and kept with the reusable plans).
5. Failures keep the genuine first `Throwable` (a `PDOException` in exception mode). Decisions rest on the library's source evidence for the operation's own first failure (`failureOf()`): a library-detected or driver-returned failure becomes `LanguageStorageException` whose previous cause is the real `MatchedMutationExecutionException`; an external or unattributed Throwable, even of that class, escapes unchanged. A duplicate code is `LanguageAlreadyExistsException` only when the evidence verifies it for the intended UPDATE.
6. The fallback link holds the named lock in a resource scope (subordinate inside a root): acquisition and release are trusted Host work, the release runs once on success or once on the persistence library's qualified cleanup (the update's own first failure with a confirmed rollback or local undo and a usable resource), the resource is stopped after any failure of the scope, and a failure of trusted work (for example a lock wait timeout) leaves no release, rollback or reuse. `isRetired()` observes the owner at call time and is never proof of clearance; the current state is the root's or attempt's own settlement, while `lastAttemptSettlement()` and `lastFailureEvidence()` are historical evidence. The package's repositories refuse a retired connection before any statement; raw aliases and the Host's own statements remain the Host's responsibility.

## Consequences

- The zero-row-update window of F07 no longer exists in these eight paths; evidence is the real-database suite on MariaDB and MySQL. F07 and #1 stay open until Lead review and Owner acceptance.
- Consumers need the connection qualification above and, for a grouped business unit, the root composition. Basic use needs no wiring.
- Persistence is unchanged; no new upstream work is requested. This decision does not authorize merge, tag, release or publication.
