# DEC-013 — Technical PHP Compatibility With Same-Major Forward Eligibility

- **Decision ID:** `DEC-013`
- **Status:** `ACTIVE`
- **Date:** `2026-12-05`
- **Decision Authority:** Owner explicitly directed removing artificial Composer minor caps, retaining same-major forward eligibility and qualifying Stable PHP 8.6 in the execution session for issue #6; the development-tool compatibility adjustment was also approved.
- **Scope / Concern:** Composer PHP eligibility, minimum-platform dependency resolution and verification-tool compatibility
- **Canonical Contract / Current Owner:** `composer.json`; Composer Package Standard §§15.1, 23.3; Runtime Security Standard; CI Workflow Standard §§6–7.1
- **Supersedes:** `DEC-004`
- **Superseded By:** None

## Context

DEC-004 coupled Composer installation eligibility to the security policy's patch floors. The newly adopted standards separate technical compatibility from actual interpreter security qualification. The runtime source uses the PHP 8.4 baseline; installed runtime dependencies declare `maatify/php-persistence` 1.1.0 `^8.4` and `maatify/exceptions` 1.1.0 `^8.2`. Those requirements do not establish the historical package patch minima.

PHPUnit 13 requires PHP 8.4.1 or later. Keeping it as the only dev constraint would prevent technical-minimum root resolution at 8.4.0 even though it is not a consumer runtime dependency. The isolated lowest-resolution study selected PHPUnit 12.5.8 at platform 8.4.0; behavioral and static verification on the final resolved graph remains required before acceptance.

## Decision

Use `require.php: ^8.4` and `config.platform.php: 8.4.0`. Composer eligibility covers PHP 8.4 and later PHP 8 minors, including forward minors, but not PHP 9. Eligibility does not certify old patches or future minors as secure or tested-supported. Do not cap Composer eligibility merely because a minor has not yet been qualified. All currently Stable admitted minors must receive applicable verification; this includes PHP 8.6, officially released on 19 November 2026. Security floors apply independently to the actual Stable interpreter used for qualifying checks, as owned by the pinned Runtime Security Standard.

Allow PHPUnit `^12.5 || ^13.4`: lowest resolution can select a PHP-8.4.0-compatible test framework, while latest resolution uses the compatible PHPUnit 13 line. Keep all applicable verification gates and behavior; framework eligibility is not permission to remove or skip tests.

Latest jobs resolve against the actual interpreter after removing root platform emulation in their ephemeral checkout. Lowest resolution uses the declared technical minimum. Real platform checks, recorded resolved versions, static/behavioral checks and both supported database engines remain required. No interpreter below a security floor is provisioned to establish technical boundary behavior; boundary versions are simulated with Composer semantics.

## Consequences

DEC-004 remains historical and is superseded atomically with this implementation and the Decision Index. Security patch updates no longer automatically change the Composer contract. A newly Stable eligible minor requires compatibility and security qualification before subsequent release/support claims, without an artificial Composer cap. A higher technical minimum or cross-major compatibility change requires its own evidence and authorization. Release qualification follows its applicable acceptance contracts. This decision does not authorize merge, release, publication, schema changes or consumer upgrades.
