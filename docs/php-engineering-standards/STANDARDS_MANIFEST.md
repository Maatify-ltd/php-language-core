# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `7f73468922d4e58b5d86cd9511e1081c28acf420`
- **Adoption Date:** `2026-11-16`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below are copied from the exact Adoption Commit recorded above.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.0.1`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `4.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `3.0.0`

No Operational Assets are adopted (`Pinned Operational Assets Set` is absent), which is a valid state under the Standards Adoption Standard.

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md)

### Activation 2: `repository-governance`

- **Profile Version:** `3.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md)

## Resolved Applicable Standards Set

These are the final Stage 2 applicable standards for the two activations at `/`. Candidate standards excluded by their canonical applicability are not listed here.

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-package-building` | `4.0.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | Direct requirement of `composer-package` at `/`; standalone Composer package |
| `std-composer-package` | `7.0.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package root is the Composer package root |
| `std-ci-workflow` | `7.0.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | Direct requirement of `composer-package` at `/`; package CI scope |
| `std-library-presentation` | `6.0.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | Direct requirement of `composer-package` at `/`; standalone reusable package presentation scope |
| `std-testing` | `3.0.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | Direct requirement of `composer-package` at `/`; package testing scope |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package owns manually maintained PHP source |
| `std-php-coding-style` | `1.0.2` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package owns manually maintained PHP code |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | Direct requirement of both active profiles; the package owns durable documentation and governance records |
| `std-decision-governance` | `1.0.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | Direct requirement of `repository-governance` at `/` |
| `std-ai-collaboration-workflow` | `13.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | Direct requirement of `repository-governance` at `/` |
| `std-github-phase-stack-workflow` | `5.0.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | Direct requirement of `repository-governance` at `/` |

## Resolution Summary

Stage 1 resolved the two active Profiles at the pinned Adoption Commit. Neither extends another. `composer-package @ /` contributes nine direct candidates and `repository-governance @ /` contributes four; `std-documentation-lifecycle` is shared, yielding 12 unique candidates.

| Candidate Standard | Activation(s) | Stage 2 result |
|---|---|---|
| `std-package-building` | `composer-package @ /` | Applicable; standalone package. |
| `std-composer-package` | `composer-package @ /` | Applicable; the package root is a Composer package. |
| `std-ci-workflow` | `composer-package @ /` | Applicable; package CI scope. |
| `std-library-presentation` | `composer-package @ /` | Applicable; standalone reusable package presentation scope. |
| `std-testing` | `composer-package @ /` | Applicable; package testing scope. |
| `std-external-provider-verification` | `composer-package @ /` | Excluded; the package owns no provider-specific contract. |
| `std-documentation-lifecycle` | both activations | Applicable; the package owns durable documentation and governance records. |
| `std-php-source-documentation` | `composer-package @ /` | Applicable; the package owns manually maintained PHP source. |
| `std-php-coding-style` | `composer-package @ /` | Applicable; the package owns manually maintained PHP code. |
| `std-ai-collaboration-workflow` | `repository-governance @ /` | Applicable; direct governance requirement. |
| `std-github-phase-stack-workflow` | `repository-governance @ /` | Applicable; direct governance requirement. |
| `std-decision-governance` | `repository-governance @ /` | Applicable; direct governance requirement. |

The conditional persistence, SQL, PDO, schema and database-test requirements owned by Package Building are active: the package owns SQL persistence on MySQL/MariaDB through direct PDO (the `maa_language_core_languages` and `maa_language_core_language_settings` tables). They remain conditional requirements inside already-applicable Standards and are not additional standards.

Per the Adoption Standard §16.1, the independent diagnostics are `composer-package @ /` — `Resolution Status: VALID`, `Exception State: NONE`; and `repository-governance @ /` — `Resolution Status: VALID`, `Exception State: NONE`.

**Local reference closure.** Every relative link inside the pinned files resolves within the pinned set, with documented non-findings: (1) `COMPOSER_PACKAGE_PROFILE.md` links to `std-external-provider-verification`, the one Candidate excluded at Stage 2, which therefore is not pinned; (2) `LIBRARY_PRESENTATION_STANDARD.md` contains illustrative template links (`README.md`, `LICENSE`, `CHANGELOG.md`, `composer.json`, `{REPOSITORY_URL}`, `{DISTRIBUTION_URL}`) that describe files of a consuming package and are not references into the pinned set.

**Pin provenance.** The Adoption Commit is the upstream `main` HEAD on 2026-11-16. Relative to the commit pinned by `Modules/Settings` (`d3dd98b8d82c8bcdd65614fe4ed80853bdcdcc73`), `std-composer-package` (`7.0.0`), `std-ci-workflow` (`7.0.0`) and `std-php-coding-style` (`1.0.2`) are newer. Only the `composer-package` and `repository-governance` Profiles are activated; no module profile.

## Related Records

- Durable engineering decisions: [Decision Index](../decisions/DECISIONS_INDEX.md).
- Gaps against the applicable standards and the wave that closes each: [Standards Conformance Register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md).
