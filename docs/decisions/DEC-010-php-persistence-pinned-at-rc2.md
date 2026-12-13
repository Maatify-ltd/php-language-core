# DEC-010 — `maatify/php-persistence` Is Pinned at Exactly Release Candidate 2

- **Decision ID:** `DEC-010`
- **Title:** `maatify/php-persistence` Is Pinned at Exactly Release Candidate 2
- **Status:** `SUPERSEDED`
- **Date:** `2026-11-23`
- **Decision Authority / Deciders:** Owner (directed in the working session of 2026-11-23 that the package relies on the newer `maatify/php-persistence` per the Package Building Standard; the Owner's verbatim wording is not reproduced here)
- **Scope / Concern:** Dependency pin
- **Canonical Contract / Current Owner:** `require.maatify/php-persistence` in both `composer.json` files, the package's (then at `Modules/LanguageCore/composer.json` in the monorepo) and the monorepo root's, which carried the same constraint
- **Supersedes:** `DEC-006`
- **Superseded By:** DEC-011

---

## Context

`DEC-009` left the pin to stage S1 of #1148, and this decision is that outcome. `DEC-006` kept the pin at `1.0.0-rc.1` because that release did not check the result of `execute()` in `getNextPosition()` and in the row-shift statements of `moveWithinScope()` (php-persistence#32). `maatify/php-persistence` `1.0.0-rc.2` (published 2026-11-18) fixes it: Ordering preserves the caller's PDO error mode, a statement failure reported through a return value raises `OrderingExecutionException`, and a failed move write enters the rollback path. `1.0.0-rc.2` also carries the Pagination capability that Package Building §11 requires for the registry's paginated reads (`DEC-009`).

---

## Decision

The package and the root `composer.json` require `maatify/php-persistence` `>=1.0.0-rc.2 <1.0.0-rc.3` (exactly `1.0.0-rc.2`; a bare version fails `composer validate --strict`). No stable release exists yet, so the pin stays an exact release candidate.

---

## Verification (recorded)

**The release and its source.** `composer show maatify/php-persistence` on a clean install of the package resolves `v1.0.0-rc.2` with source and dist reference `71dc61548e48fd053376db69149a00bc87069b70` (dist: `https://api.github.com/repos/Maatify-ltd/php-persistence/zipball/71dc61548e48fd053376db69149a00bc87069b70`, Packagist time `2026-11-18T06:59:08+00:00`). The GitHub tag `v1.0.0-rc.2` of `Maatify-ltd/php-persistence` is a lightweight tag on the same commit `71dc61548e48fd053376db69149a00bc87069b70`, and the release notes link to that commit's reference document. The published release, its tag and the installed source are one revision.

**Final results on this change.** Package gates on a clean copy (`composer install` resolved the revision above): `check:static` passes; `test:unit` 680 tests pass; `test:integration` 217 tests pass on MariaDB 11 and on MySQL 8.4 (two runs each); `verify:examples` and `verify:consumer` pass. The Host `composer check:all` passes every job (quality, user-non-integration, user-integration-payment, user-integration-remaining, admin, admin-db, sanitized-snapshot, preparation-upload) and the root `composer.json` resolves `maatify/php-persistence` `v1.0.0-rc.2` together with `maatify/php-i18n` `v1.0.0-rc.1` (unchanged). The assertions that name the pin (`ConsumerChecks::PERSISTENCE_PIN`, its test, the documentation tests) were changed together with the constraint in this change.

---

## Consequences

- `ConsumerChecks::PERSISTENCE_PIN` is `v1.0.0-rc.2`; moving the pin again changes the `composer.json` constraints (package and root) and that constant together.
- The ordering guard `PdoStatements::requireExceptionMode` (the package refuses ordering operations on a connection that does not throw) was introduced because of the rc.1 defect. It was kept by this decision and lifted afterwards in a separate, tested change (register row H11, `private integration record`): rc.2 checks every statement of its Ordering operations, so the package now runs them in every PDO error mode and maps the library's execution exceptions to `LanguageStorageException`.
- The Host's migration from `maatify/persistence` to `maatify/php-persistence` stays `private integration record`; when this decision was written no Host code used `maatify/php-persistence` directly (only this package did). Since stage S4 of #1148 (#1180) one Host class does: `PdoLanguageQueryReader` builds the `PageRequest` it passes to `LanguageSearchPageReaderInterface::searchPage` (the paginator itself is still called only by this package). The pin and its source of truth do not change: the exact release-candidate version is the one in both `composer.json` files (the package's and the root's, the same constraint), and the Host's wider migration stays #1017.
- This decision does not authorize a stable release of this package.

---

## Boundaries & Non-Goals

It does not change `maatify/php-i18n` (pinned separately at `rc.1`), does not remove the ordering guard, and does not decide the Pagination API shape of the registry reads (`DEC-009`, `private integration record`).
