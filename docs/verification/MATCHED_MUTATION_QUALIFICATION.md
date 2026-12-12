# Matched-mutation API qualification — issue #1

## Boundary and status

The baseline is `main@2b3d7adf8eb0a0da1f75ea13445a137e7edb610a`. This record qualifies the published dependency and diagnoses the repository race. It does **not** claim that the race is fixed, authorize a public contract change, or qualify a release. Runtime implementation is on hold for an Owner decision on the compatibility boundary below. The ongoing work is [issue #1](https://github.com/Maatify-ltd/php-language-core/issues/1).

## Published capability

Composer resolves `maatify/php-persistence v1.1.0`, source/dist revision `41bf988a10af522168de18a835947309b03b8376`. Its published reference documents `PdoSafeMatchedMutationAttempt::runByIdentity()` and `SafeMatchedIdentityMutationPlan`. The installed attempt file has Git blob `f8415010510836ac5b27d117effb499436ad3a73`, matching the file metadata at that revision. The API is available in the declared `^1.1` floor; no unreleased contract is used.

The identity entry point admits the unsigned INT domain including zero, unlike the positive-integer-only entry point. It locks a matching target before the UPDATE, handles changed/no-op results independently from FOUND_ROWS, and automatically selects owned settlement or a caller-owned savepoint from the qualified state. The caller must inspect the terminal receipt before further SQL and must retire all connection aliases when discard is required. Exact signatures and full prerequisites remain owned by the [published dependency reference](https://github.com/Maatify-ltd/php-persistence/blob/41bf988a10af522168de18a835947309b03b8376/PHP_PERSISTENCE_PACKAGE_REFERENCE.md#523-safe-matched-mutation).

## Real database evidence

Verification used PHP 8.5.13 and the canonical disposable orchestration. Both MariaDB 11.8.9 and MySQL 8.4.13 were tested; fixture tables, containers and volumes were removed afterward.

### Existing defect

```bash
scripts/with-integration-db.sh php tests/Diagnostics/MatchedMutationRaceProbe.php
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mysql:8.4 scripts/with-integration-db.sh php tests/Diagnostics/MatchedMutationRaceProbe.php
```

This diagnostic intentionally exits 1 when it observes false success. It is separate from the normal passing suites. A real PDOStatement subclass schedules a second connection's INSERT immediately after the repository's successful zero-row UPDATE and before its existence read. It does not mock the UPDATE, INSERT, persisted values or lock behavior. This controlled statement-class fixture diagnoses the existing algorithm; it is **not** an eligible connection for the shared API and cannot serve as its GREEN proof.

For each engine, 18 combinations exercise direction/icon/sort_order, default/FOUND_ROWS connections and autocommit/caller-owned READ COMMITTED/REPEATABLE READ:

| Boundary | Cases per engine | Observation |
|---|---:|---|
| Autocommit | 6 | Repository returns true although the competing INSERT's values remain unchanged. |
| Caller READ COMMITTED | 6 | The same false success, with the caller transaction still open. |
| Caller REPEATABLE READ | 6 | The missing-row gap lock blocks the competing INSERT; the repository returns false. |

There are 12 observed false successes per engine. A zero affected-row count followed by existence is not proof that this mutation applied its requested values. No GREEN or concurrency acceptance is claimed for a replacement implementation.

### Eligible API and incompatibility control

```bash
scripts/with-integration-db.sh vendor/bin/phpunit --filter MatchedMutationApiQualificationIntegrationTest
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mysql:8.4 scripts/with-integration-db.sh vendor/bin/phpunit --filter MatchedMutationApiQualificationIntegrationTest
```

The retained qualification tests use native non-persistent PDO with the default statement class and multi-statements explicitly disabled at construction. Strict sessions cover default/FOUND_ROWS, all three PDO error modes, autocommit and caller RC/RR: changed/no-op/missing/zero identities, actual stored values, terminal disposition, pending caller writes and caller rollback ownership. Eighteen positive cases per engine passed in the exploratory run (270 assertions each); the retained suite including the non-strict compatibility control passed 19 tests / 274 assertions per engine.

The control establishes an actual contract mismatch: under `sql_mode=''`, LanguageCore's existing valid raw sort-order update succeeds, but the shared API refuses the same connection before writing, with `InvalidTransactionConfigurationException` and `NoAccess`. The reference and the existing column-limit tests promise valid operations in non-strict sessions; this is not permission to change the Host's session silently.

## Required decision before runtime implementation

Direct substitution is not compatible with the current contract. In addition to the observed strict-mode mismatch, adoption must reconcile the API's exact/native non-persistent connection prerequisites, default statement class, session/alias guarantees and failure/discard boundary. Silent-mode driver diagnostics currently become a previous PDOException in LanguageStorageException; the new API exposes its own execution exception and settlement data. That mapping must not fabricate an original driver error. The existing fallback path also releases a named lock after failure; that cannot run blindly after a discard-required matched mutation.

Two possible directions remain unresolved:

1. Preserve the existing public connection/failure contract and propose/qualify the missing shared capability in php-persistence before integrating it here.
2. Obtain explicit Owner approval for the narrower connection/session prerequisites and revised failure/retirement contract before the first RC, then implement and verify the thin adapter with corresponding contract documentation.

Package Building Standard §11 requires the eligible shared capability and its Missing Capability path. It does not authorize copying a replacement transaction/matched-update algorithm locally. No session-mode mutation, hidden legacy fallback, dependency downgrade, local substitute, schema edit or external-consumer edit is part of this qualification.

After the decision, implement on the same work branch/PR, prove the chosen runtime path on native eligible connections with real concurrency, preserve no-op and caller ownership, reconcile fallback cleanup, and complete affected/full verification and direct review. The passing qualification tests alone do not close issue #1.

## Resumption on php-persistence 1.2.0

The work resumes on the same branch and PR from `b30a3c4eaade2df79e9c8f889aec211cfc698b76` (BASE `2b3d7adf8eb0a0da1f75ea13445a137e7edb610a`). Stable [v1.2.0](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0) (`2b8c10cd4d969d104c424d87b6f5a9cb4425285c`) was installed from the published artifact; its [Package Reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.2.0/PHP_PERSISTENCE_PACKAGE_REFERENCE.md) and [Usage Guide](https://github.com/Maatify-ltd/php-persistence/blob/v1.2.0/docs/guides/USAGE_GUIDE.md) are the contract. Nothing unpublished is used.

### Inventory

`PdoStatements::update()` has two callers: `PdoLanguageRepository::updateLanguage()` (`updateName`, `updateCode`, `clearFallbackLanguage`, and `writeFallbackLanguage` inside the `GET_LOCK` section of `linkFallbackUnlessCycle`) and `PdoLanguageSettingsRepository::updateSettings()` (`updateDirection`, `updateIcon`, `updateSortOrder`). Both run on whatever `PDO` the Host supplies, and the documented contract places no requirement on it beyond an error mode.

### What 1.2.0 closes

`PdoSafeMatchedMutationAttempt::withGuardedNonStrict()->runByIdentity()` removes the strict-mode blocker recorded above: the non-strict control now has an eligible API for valid updates (zero-warning counts only; it does not prove strict equivalence), with automatic ownership (autocommit Owned, an active caller transaction JoinHost) and unsigned INT identity including zero. `PdoMatchedMutationOwner` / `runByIntegerLookup()` / `newTransaction()` / `scope()` are not needed for #1: the bound path refuses a caller-owned transaction outside a root, which this package must keep supporting, and the integer lookup does not add what the identity entry point already gives.

### Remaining incompatibility (evidence)

`MatchedMutationConnectionEligibilityIntegrationTest` (MariaDB 11.8.9 and MySQL 8.4.13, with the qualification suite: 25 tests, 296 assertions each) runs the same valid update through the repository and through the guarded API on connection shapes the repository serves today:

| Connection shape | Repository today | Guarded API |
|---|---|---|
| Native, multi-statements disabled | Works | Works |
| Driver defaults (shape of every package example and the Consumer harness) | Works | Admitted, but "multi-statements disabled at construction" is a Host prerequisite that the library cannot detect |
| Persistent connection | Works | Refused before any write (`InvalidTransactionConfigurationException`, `NoAccess`) |
| User `PDOStatement` subclass | Works | Refused before any write |
| Idle session with autocommit disabled | Works | Refused before any write |

Adopting the API directly would therefore narrow the accepted connection contract and impose a Host prerequisite (multi-statements off) on consumers, and the receipt's `DiscardRequired` stops every alias, so the `GET_LOCK` section of `linkFallbackUnlessCycle` could no longer run its `RELEASE_LOCK`. The lead's rules forbid narrowing the connection contract, changing public semantics, forcing a consumer migration, a hidden legacy fallback (which would keep F07 for the refused shapes), and a local copy of the engine. Runtime implementation is therefore **not** done in this revision, the Composer floor stays `^1.1` (no code adopts a 1.2.0 API; the new test skips explicitly on 1.1.x), and F07 stays open.

### Alternatives for the Lead

1. **Owner approval to narrow** (smallest change): approve refusing persistent, subclassed-statement and autocommit-off connections and requiring multi-statements disabled, with a documented `LanguageStorageException`/domain mapping for `InvalidTransactionConfigurationException`, `MatchedMutationExecutionException` (the first driver `Throwable` still propagates unchanged; a duplicate code is classified from its `driverCode` 1062) and a retirement path that skips `RELEASE_LOCK` after `DiscardRequired`. Then raise the floor to `^1.2` and implement the thin adapter plus the RED/GREEN matrix.
2. **Missing capability in php-persistence**: request a matched-mutation admission that covers these shapes (or a documented per-shape decision), then adopt it unchanged.
