# DEC-006 — `maatify/php-persistence` Stays Pinned at Exactly Release Candidate 1

- **Decision ID:** `DEC-006`
- **Title:** `maatify/php-persistence` Stays Pinned at Exactly Release Candidate 1
- **Status:** `SUPERSEDED`
- **Date:** `2026-11-18`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Dependency pin
- **Canonical Contract / Current Owner:** `composer.json` `require.maatify/php-persistence`
- **Supersedes:** None
- **Superseded By:** `DEC-010`

---

## Context

`composer.json` requires `maatify/php-persistence` `>=1.0.0-rc.1 <1.0.0-rc.2`, so only `v1.0.0-rc.1` can be installed; the Host's move to `rc.2` follows `private integration record`. Release candidate 1 does not check the result of `execute()` in `getNextPosition()` and in the row-shift statements of `moveWithinScope()` (reported upstream as `Maatify-ltd/php-persistence#32`).

---

## Decision

The pin stays at `rc.1` for now: the constraint is **not** changed in W6, `rc.2` is out of range by design, and the CI "lowest dependencies" leg resolves the same exact release as the latest one.

The Owner decided this in the working session of 2026-11-18; the decision was relayed to the executing session by the lead session of the extraction umbrella (#971, #972). The Owner's verbatim wording was not relayed and is not reproduced here.

---

## Rationale

The package runs its ordering operations only on a connection in `ERRMODE_EXCEPTION` and raises `LanguageStorageException` otherwise, before the persistence operation runs a statement (`PdoStatements::requireExceptionMode`), so the upstream defect cannot be reached through the package. Evidence: register rows 11 and H11, `LanguageCoreSilentOrderingIntegrationTest` (real failing statements on a silent connection), `PdoLanguageSettingsRepositoryIntegrationTest::test_the_ordering_operations_refuse_a_connection_that_does_not_throw`.

---

## Consequences

- Moving to `rc.2` is a separate change with its own verification and decision; until then a dependency range widening would admit untested code.
- The Consumer Verification Harness expects exactly this release: `ConsumerChecks::PERSISTENCE_PIN` (`tests/Consumer/Lib/ConsumerChecks.php`, `v1.0.0-rc.1`, with the matching case in `ConsumerChecksTest`). Moving to `rc.2` must change the `composer.json` constraint and that constant together, in one change.
- The Review limits of every pull request that changes dependency resolution state this pin.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime contract by itself.
