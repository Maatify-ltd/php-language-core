# DEC-004 — The PHP Constraint Follows the Composer Package Standard Literally, Without Forward Eligibility

- **Decision ID:** `DEC-004`
- **Title:** The PHP Constraint Follows the Composer Package Standard Literally, Without Forward Eligibility
- **Status:** `SUPERSEDED`
- **Date:** `2026-11-18`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** PHP platform contract
- **Canonical Contract / Current Owner:** `composer.json` `require.php`; [COMPOSER_PACKAGE_STANDARD.md](../php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md) §15.1 and §15.1.1
- **Supersedes:** None
- **Superseded By:** `DEC-013`

---

## Context

The `require.php` constraint is `>=8.4.27 <8.5.0 || >=8.5.12 <8.6.0` (the per-minor security patch floors of the standard). The standard allows, but does not require, forward Composer eligibility within the PHP major (for example `<9.0.0`).

---

## Decision

The constraint stays as it is: **no forward eligibility**. A future PHP minor is admitted only together with its verification (floor table, matrix leg), as the standard describes for a Stable minor without a floor. This is the same decision as the sibling package `maatify/php-settings` (its DEC-004).

The Owner decided this in the working session of 2026-11-18; the decision was relayed to the executing session by the lead session of the extraction umbrella (#971, #972). The Owner's verbatim wording was not relayed and is not reproduced here.

---

## Rationale

Evidence: `COMPOSER_PACKAGE_STANDARD.md` §15.1 (forward eligibility is a MAY and "does not establish security qualification or tested support for a future minor"); `CI_WORKFLOW_STANDARD.md` §7.1 (the constraint boundary is verified deterministically, including that the first patch of the next minor without a floor is rejected). Where the Owner stated no further reason, none is supplied.

---

## Consequences

- `composer verify:php-constraint` proves each floor accepted, the patch below it rejected and `8.6.0` rejected.
- Closes register row 4.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime contract by itself.
