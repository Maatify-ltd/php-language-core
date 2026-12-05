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
