# DEC-003 — The MySQL/MariaDB Claim Is Kept and Both Engines Are Verified in CI

- **Decision ID:** `DEC-003`
- **Title:** The MySQL/MariaDB Claim Is Kept and Both Engines Are Verified in CI
- **Status:** `ACTIVE`
- **Date:** `2026-11-18`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Supported database engines / CI verification
- **Canonical Contract / Current Owner:** `composer.json` `require.ext-pdo_mysql`, the Package Reference, `compose.integration.yaml`, `.github/workflows/ci.yml`
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The Package Reference and `composer.json` describe the persistence as MySQL/MariaDB-compatible, while the Integration evidence of W5 was produced on MariaDB 11.8 only. The CI Workflow Standard requires the CI to verify the engine the package claims.

---

## Decision

The package keeps its MySQL/MariaDB claim, and the CI matrix verifies **both MariaDB 11.8 and MySQL 8.4 (LTS)** with the same Integration suite, through one Compose definition whose image is a parameter (`LANGUAGE_CORE_INTEGRATION_DB_IMAGE`).

The Owner decided this in the working session of 2026-11-18; the decision was relayed to the executing session by the lead session of the extraction umbrella (#971, #972). The Owner's verbatim wording was not relayed and is not reproduced here.

---

## Rationale

Evidence in the repository: a spike run of the whole Integration suite (165 tests) on `mysql:8.4.13` passed 164 tests unchanged, the one failure being the MariaDB spelling of `information_schema` values in `SchemaAppliedToDatabaseIntegrationTest` (since normalized for both engines); `PACKAGE_BUILDING_STANDARD.md` requires a claimed persistence backend to be protected by real persistence verification, and `CI_WORKFLOW_STANDARD.md` §11 requires one parameterized Compose definition for several service versions.

---

## Consequences

- Every CI leg runs the Integration suite on a real engine; the matrix lists `mariadb:11.8` and `mysql:8.4` on both PHP minors.
- The Compose definition serves both images (both `MYSQL_*` and `MARIADB_*` variables, an engine-aware health check, the client chosen by the orchestration script).
- A third engine or version enters the claim only together with a matrix leg.
- Evidence on hosted runners: the matrix ran green on GitHub in a rehearsal repository (`Maatify-ltd/lc-ci-rehearsal-20261118`, run 44329539043, copy of the tree at `integration-host` `1afe4edb`): both engines on PHP 8.4 and on PHP 8.5.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime contract by itself.
