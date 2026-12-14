# Matched-mutation API qualification — issue #1

## Historical record (php-persistence 1.1.0)

Sections up to "Required decision before runtime implementation" record the 1.1.0 qualification and the RED evidence as they were; they are not the current state. The 1.2.0 study that followed is also historical. The one current record is [Implementation under the approved Direction A](#implementation-under-the-approved-direction-a-dec-014) at the end.

### Boundary and status (historical)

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

**Historical reference.** These commands are the RED diagnostic as it ran at commit [`b30a3c4e`](https://github.com/Maatify-ltd/php-language-core/tree/b30a3c4eaade2df79e9c8f889aec211cfc698b76), with the dependency set and fixture of that commit (a controlled `PDOStatement` subclass and multi-statement schema setup, before Direction A). On the current HEAD the setup differs (the fixture connection disables multi-statements) and the bound matched API refuses a statement-class hook, so the commands are NOT presented as a current reproduction of the behavioral RED, and the RED is never run as part of the GREEN evidence. This diagnostic intentionally exits 1 when it observes false success. It is separate from the normal passing suites. A real PDOStatement subclass schedules a second connection's INSERT immediately after the repository's successful zero-row UPDATE and before its existence read. It does not mock the UPDATE, INSERT, persisted values or lock behavior. This controlled statement-class fixture diagnoses the existing algorithm; it is **not** an eligible connection for the shared API and cannot serve as its GREEN proof.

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

## Pre-implementation study on 1.2.0 (historical)

**Historical status at the time of this study: qualification only, no runtime change yet.** It is superseded by the implementation record below. Work resumed on the same branch and PR from `b30a3c4eaade2df79e9c8f889aec211cfc698b76` (BASE `2b3d7adf8eb0a0da1f75ea13445a137e7edb610a`) under the governing Persistence decisions ([D2/D3](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7453426558), [Direction A](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7453589261), [STOP-1/2](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7453999554), [final integration contract](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7572349666)). The eligibility conditions of the shared API are known and kept by D2; they are integration prerequisites, not a reason for new upstream work. The artifact used is Stable `maatify/php-persistence v1.2.0`, `2b8c10cd4d969d104c424d87b6f5a9cb4425285c`, from its [Package Reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.2.0/PHP_PERSISTENCE_PACKAGE_REFERENCE.md) and [Usage Guide](https://github.com/Maatify-ltd/php-persistence/blob/v1.2.0/docs/guides/USAGE_GUIDE.md). At that time the declared floor was still `^1.1`; the floor is now `^1.2` and the positive control no longer skips.

### Positive control (non-strict)

`MatchedMutationApiQualificationIntegrationTest::test_guarded_non_strict_factory_accepts_the_valid_update_the_strict_only_attempt_refuses` runs the same valid raw update that the historical control shows refused by the strict-only attempt, in `sql_mode=''`, through `PdoSafeMatchedMutationAttempt::withGuardedNonStrict()->runByIdentity()`: it returns `true`, the stored value is read back from a second connection, the receipt is `IdleConfirmed` and no transaction is left open. It proves valid updates with zero counted diagnostics only, not strict equivalence or equivalence for every diagnostic.

### Inventory: the eight shared UPDATE paths (before the change)

`PdoStatements::update()` is called by `PdoLanguageRepository::updateLanguage()` (`setActive`, `updateName`, `updateCode`, `clearFallbackLanguage`, and `writeFallbackLanguage` inside the `GET_LOCK` section of `linkFallbackUnlessCycle`) and by `PdoLanguageSettingsRepository::updateSettings()` (`updateDirection`, `updateIcon`, `updateSortOrder`): eight paths, all returning "target matched", every one inside whatever transaction boundary the Host supplies.

### Composition by transaction boundary (Direction A, no new study)

| Boundary | Exact API | Ownership / lookup | Failure evidence | Cleanup |
|---|---|---|---|---|
| Autocommit, no Host transaction | Guarded `runByIdentity()` (unbound, `null` ownership) or `PdoMatchedMutationOwner::guardedNonStrictIdentity()` + `newAttempt()` | Owned: the API commits. Identity inside the plan domain `0..4294967295` | Unbound: coarse receipt (`settlement()`). Bound: `failureOf()` incl. `verifiedTargetExecuteDuplicate` | Receipt read before any further SQL |
| Raw caller-owned RC/RR transaction | Only the unbound guarded `runByIdentity()` (`null` ownership selects JoinHost). The bound family refuses a raw Host transaction outside its own root, so it is **not** used here and nothing is moved into a root | JoinHost: savepoint inside the caller's transaction, caller keeps ownership | Coarse receipt only; no `failureOf()` on this path | `DiscardRequired` stops every alias |
| `writeFallbackLanguage` (named lock + locking reads) | Same as the two rows above for the UPDATE itself; a bound `scope()` plus `hostWork()` composition needs an idle autocommit session and cannot hold a raw caller transaction | as above | as above | see contract decisions 3 and 4 |

Out-of-domain identity: `runByIdentity()` refuses a value outside `0..4294967295` before any I/O (`NoAccess`), while the repository returns `false` today (`UnsignedStoredIdentityIntegrationTest`). `runByIntegerLookup()` (DEC-055) gives `false` for a BIGINT-envelope value outside the column range, but it exists only on the bound attempt, which refuses a raw caller-owned transaction.

### Contract decisions (HISTORICAL proposals, open at the time of the study; their actual disposition is recorded below)

1. **Qualified Host construction.** The shared API requires an exact native non-persistent `PDO`/`Pdo\Mysql`, the default statement class and multi-statements disabled at construction, with an idle session in autocommit (or an active Host transaction). The package's own examples and Consumer harness use driver defaults. Which of these become documented prerequisites of LanguageCore, and the exception raised for a refused connection (`InvalidTransactionConfigurationException` today, nothing written), is an Owner contract decision. No consumer connection configuration was inspected for this record (none is available read-only here); absence of evidence does not show a shape is unused.
2. **Out-of-domain identity.** Either keep `false` by a pre-check before any SQL (this changes the SQL order and the gap-lock behavior of the missing path recorded in `LanguageCoreMatchedTargetLocksIntegrationTest`) or accept the API's refusal.
3. **Previous cause and duplicate classification.** In exception mode the first genuine `PDOException` escapes unchanged. In silent/warning mode and for a counted diagnostic the API raises `MatchedMutationExecutionException`, whose `sqlState`/`driverCode` are not an original driver error: it can be carried as the previous cause but no `PDOException` may be fabricated. A code duplicate (`updateCode`, 1062) is provable only through the bound `failureOf()` (`verifiedTargetExecuteDuplicate`), which is unavailable for a raw caller-owned transaction; `driverCode` 1062 or stage `Update` alone is not proof that the intended UPDATE failed, and a genuine Host `Throwable` is not a library-detected failure.
4. **Retirement and outer ownership.** After `DiscardRequired` the repository must send no `RELEASE_LOCK`, no rollback and no further SQL, and the Host must learn that the connection and its aliases are retired. Today the repository exposes no channel for the receipt, so skipping the release alone would leave the outer rollback/reuse undecided; the channel (documented exception or accessor) is a public-semantics change.
5. **External transaction ownership.** JoinHost keeps the caller's transaction and savepoint ownership; the repository must not move it into a root.

**Actual disposition (the proposals above stay historical and are not the approved contract).** The Owner's authorization (PR comment `7656274945`, DEC-014) approved a different integration boundary, **Direction A**: a shared bound owner per qualified connection and a Host-retained root for grouped work, with a matched update refused inside a raw caller-owned transaction. Proposal 5 (JoinHost, raw transaction, no root) was therefore **not adopted**; the qualification (1), out-of-domain (2), provenance (3) and retirement (4) proposals were settled as recorded in DEC-014 and in the implementation section below. At the time of this study no runtime adapter existed.

## Implementation under the approved Direction A (DEC-014)

**Status: implemented and accepted. PR #9 merged into main as `0b21c0b` (Fix F07 matched mutations via Persistence 1.2 (DEC-014)). F07 is closed. Post-merge CI: 14/14 PASS.** Accepted HEAD `4f168d686b485af8b8693a72a687e8d06e22765b`; integrated tree `c4bf663fa442d16a028b0bb6b879f2eca6de9eaf`; squash commit `0b21c0b84b0ce57f83aaa79797b903f2ffb23379`; accepted PR CI [49091782928](https://github.com/Maatify-ltd/php-language-core/actions/runs/49091782928); main CI [49092672590](https://github.com/Maatify-ltd/php-language-core/actions/runs/49092672590) ([post-merge reconciliation](https://github.com/Maatify-ltd/php-language-core/pull/9#issuecomment-7670067431)). The cumulative inventory and all CI runs are in [PR #9](https://github.com/Maatify-ltd/php-language-core/pull/9).

The Owner approved Direction A (PR comment `7656274945`; decision [DEC-014](../decisions/DEC-014-bound-matched-mutation-owner.md)), not the historical proposals above verbatim: the integration boundary is the shared root with raw-transaction refusal. The eight paths run through one shared `PdoMatchedMutationOwner::guardedNonStrictIdentity($pdo)` per qualified connection (`LanguageCoreMatchedMutations::for($pdo)->owner()`), with reusable UINT32 plans and a fresh `runByIntegerLookup()` per update; the floor is `^1.2` (v1.2.0, `2b8c10cd4d969d104c424d87b6f5a9cb4425285c`).

- **Admission before SQL (the matched mutation and its discovery path).** On this path the package sends no SQL of its own before the persistence library admitted the connection; this is not a claim about the Basic service's validation and read operations, whose pre-reads, creation and upsert send ordinary SQL as before. The actual database name is read once as trusted `hostWork` inside a short resource scope of the first matched update (or by `adoptSchema()` in a Host's own scope) and kept with the reusable plans for the life of the connection; a stopped or retired connection is refused in memory first, also for the package's read methods (`LanguageCoreMatchedMutations::fence()`), and a raw caller transaction is refused by the library's own admission (at most its probes reach the server).
- **Lookup, then update.** A missing target is `false` after a settled lookup (also outside UINT32), without UPDATE and without a gap lock held after the lookup. `linkFallbackUnlessCycle` additionally decides a missing language with its own locking pre-read: that read can hold a gap under REPEATABLE READ inside a root until the root ends, not under READ COMMITTED, and its `false` carries no bound attempt (both measured on MariaDB and MySQL).
- **Provenance.** The genuine first failure is preserved. Only the operation's own first failure that the persistence evidence attributes to the library or to a driver-returned failure becomes `LanguageStorageException` with the real previous cause; an external Throwable (a warning handler's, even of the same class), an unattributed failure and every configuration or lifecycle refusal escape unchanged. A duplicate code is `LanguageAlreadyExistsException` only when `failureOf()` verifies the intended UPDATE execute.
- **Retirement and handoff.** `isRetired()` observes the owner at call time. A Host retains its root and reads its settlement (host action and transaction outcome) on return and on throw before further SQL; `lastAttemptSettlement()` and `lastFailureEvidence()` are historical evidence of the last attempt that ran, never clearance. `false` is never proof that a connection is clear. The package does not fence raw aliases, other readers or the Host's own statements.
- **Fallback scope.** Acquisition, locking reads and release are trusted Host work in a persistence scope; the release runs once on success or once on the library's qualified cleanup (the update's own first failure with a confirmed local undo or rollback and a usable resource, inside a root with the root transaction still active), and after a failure the resource is stopped (a normal successful release leaves the owner usable: the tests reuse it after success; retirement applies to failures).

Real-database evidence (MariaDB 11.8 and MySQL 8.4): `MatchedMutationRuntimeIntegrationTest` (all PDO error modes x default/FOUND_ROWS x strict/non-strict x autocommit/READ COMMITTED/REPEATABLE READ x changed/no-op/missing/zero/outside-domain, root rollback, raw-transaction refusal with its statement count), `MatchedMutationConcurrencyIntegrationTest` (a second process; the witness is the locking lookup in flight on the server, then commit or rollback of the competitor), `MatchedMutationFailureIntegrationTest` (verified duplicate in three modes, a same-class external Throwable, library/driver failures, retirement without further SQL, stop observed at call time, refused acquisition, non-affirmative release, fallback gap behavior per isolation, pending/commit/rollback with retained roots). **Evidence boundaries of the retired fallback-lifecycle obligations (source / native / simulated).** Native, on the public operation: acquisition refused by another session's named lock, a lock-wait failure of the fallback's own read, a failed update with the qualified cleanup (released once, connection retired, no further SQL), the first failure kept when the cleanup also fails, a lost session, and the lock's disposition after every normal result (`MatchedMutationFailureIntegrationTest`, `PdoLanguageRepositoryIntegrationTest`, `LanguageManagementServiceIntegrationTest`). Source-level: the mapping of both library exception types by their own evidence (`PdoMatchedUpdateTranslateTest`). Helper-level and SIMULATED (statement doubles through Reflection, not the public operation, not native fault injection): only an affirmative acquisition/release result and a confirmed cursor close are a normal result, and a throwing read keeps its identity (`PdoFallbackLockHelpersTest`; the Reflection witness of the failed release after a natural result is named as helper-level). No native induction of a non-affirmative release on the public operation is claimed.

The original RED (a competing insert between a zero-row UPDATE and its existence read) stays as the historical diagnostic of the earlier sections; no PDOStatement hook is presented as GREEN. The unit suite no longer holds the former PDO-double lifecycle tests of the fallback: the doubles are ineligible for the persistence library's exact-class admission, so the former double-based obligations are now evidenced by a MIX: the native tests listed above for the behaviors a real server can exhibit, and simulated evidence (statement/PDO doubles and test-only seams) for the rest; no blanket native coverage is claimed. Evidence that is NOT native is labelled as such where it is used: statement/PDO doubles (for example the unit witnesses that a failed `closeCursor()` after a successful INSERT is never a duplicate, or the `PdoStatements::closeCursor` helper) and the harness' test-only probes (`WorkloadDisposal`, the injected throw of the consumer protection tests) are simulated evidence, not native fault injection.
