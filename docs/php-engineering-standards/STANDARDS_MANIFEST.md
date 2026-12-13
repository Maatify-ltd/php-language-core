# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `14505abd4e3790a02c0e0830aa3bd273ebbc0e70`
- **Adoption Date:** `2026-12-05`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below are exact upstream copies from the recorded Adoption Commit.

- [STANDARDS_ADOPTION_STANDARD_AR.md](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.0.2`
- [COMPOSER_PACKAGE_PROFILE.md](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `6.0.0`
- [REPOSITORY_GOVERNANCE_PROFILE.md](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

No Operational Assets are adopted. `Pinned Operational Assets Set` is absent; no mixed pinning or local edits to upstream content are used.

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `6.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [COMPOSER_PACKAGE_PROFILE.md](standards/profiles/COMPOSER_PACKAGE_PROFILE.md)

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [REPOSITORY_GOVERNANCE_PROFILE.md](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md)

## Resolved Applicable Standards Set

The final Stage 2 set contains 13 applicable standards. Excluded candidates are not pinned.

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-github-phase-stack-workflow` | `5.0.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /` |
| `std-ai-collaboration-workflow` | `13.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /` |
| `std-public-contract-evolution` | `1.0.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | `composer-package @ /`; `repository-governance @ /` |
| `std-decision-governance` | `1.0.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /` |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | `composer-package @ /`; `repository-governance @ /` |
| `std-ci-workflow` | `10.1.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /` |
| `std-composer-package` | `10.0.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /` |
| `std-library-presentation` | `7.0.1` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /` |
| `std-package-building` | `7.1.1` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /` |
| `std-php-coding-style` | `1.0.3` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /` |
| `std-php-runtime-security` | `1.0.0` | [PHP_RUNTIME_SECURITY_STANDARD.md](standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) | `composer-package @ /` |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /` |
| `std-testing` | `5.1.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /` |

## Resolution Summary

Stage 1 resolves the two active Profiles at the exact Adoption Commit. Both declare `Extends: None`; there are no inherited or unused Profiles. Composer Package contributes 11 direct candidates and Repository Governance contributes five. Documentation Lifecycle and Public Contract Evolution are shared, producing 14 unique candidates. All referenced upstream files and mandatory IDs/versions exist; no inheritance cycle or additional reference is present.

### Stage 2 applicability at `/`

| Candidate Standard | Artifact facts and canonical result |
|---|---|
| `std-github-phase-stack-workflow` | Applicable: governed Git/PR execution and integration boundaries. |
| `std-ai-collaboration-workflow` | Applicable: repository collaboration and direct engineering acceptance. |
| `std-public-contract-evolution` | Applicable (§1): documented public PHP contracts are available outside the package implementation and have external consumer integrations. Versioned Composer publication remains unproven; availability of contracts is distinct from the exact-version Publication State. |
| `std-decision-governance` | Applicable: governed repository with durable local engineering decisions. |
| `std-documentation-lifecycle` | Applicable: durable technical documentation, governance and historical engineering records. |
| `std-external-provider-verification` | Excluded (§1): owns no provider-specific endpoint, authentication, serialization, mapping or webhook contract. Provisionable MySQL/MariaDB are repository-controlled Integration services (§3), not external providers. |
| `std-ci-workflow` | Applicable (scope): owns independent reusable-package CI and release qualification. |
| `std-composer-package` | Applicable (§3): repository root is the reusable Composer package root. |
| `std-library-presentation` | Applicable (§3): standalone PHP Composer library with consumer-facing public contracts and artifact-owned presentation. |
| `std-package-building` | Applicable (§1): standalone reusable PHP package; owns direct PDO SQL, schema, transactions and concurrency. |
| `std-php-coding-style` | Applicable (§3): manually maintained PHP in source, tests, examples, scripts and configuration. |
| `std-php-runtime-security` | Applicable (§1): owns standalone Composer-package CI and release qualification. Host runtime enforcement is outside this artifact. |
| `std-php-source-documentation` | Applicable: manually maintained PHP runtime source and public API documentation. |
| `std-testing` | Applicable (§§1–3): package-owned behavior, real persistence, public workflows and external-consumer verification. |

The conditional SQL/PDO/schema/persistence requirements remain active inside the applicable Package Building Standard. This is a package-only repository: no Host or module Profile is activated. Both activation diagnostics are `Resolution Status: VALID`, `Exception State: NONE`; their aggregate is `VALID`.

### Local reference closure

The 16 pinned files preserve upstream relative layout. Required relative references between applicable standards and control inputs resolve inside this set. The Composer Package Profile retains its Stage 1 reference to the upstream-only external-provider candidate; that structural candidate is verified at the exact commit and is not an applicable-file dependency. Illustrative links inside fenced templates are not local dependencies: Library Presentation uses package-file/URL placeholders, and Public Contract Evolution §8.4 explicitly labels its sample contract/evidence paths hypothetical. No non-applicable Standard is copied as reference support. Central versioning policies referenced by filename are not added to the adoption set.

### Upgrade and version integrity

This reviewed upgrade replaces `7f73468922d4e58b5d86cd9511e1081c28acf420` with `14505abd4e3790a02c0e0830aa3bd273ebbc0e70`, the verified upstream `main` snapshot selected for this upgrade. Normal engineering tasks use this local snapshot; they do not float with upstream.

| Artifact ID | Previous adopted version | Adopted version |
|---|---|---|
| `std-standards-adoption` | `5.0.1` | `5.0.2` |
| `composer-package` | `4.0.0` | `6.0.0` |
| `repository-governance` | `3.0.0` | `4.0.0` |
| `std-github-phase-stack-workflow` | `5.0.0` | `5.0.0` |
| `std-ai-collaboration-workflow` | `13.0.0` | `13.0.0` |
| `std-public-contract-evolution` | `Not adopted` | `1.0.0` |
| `std-decision-governance` | `1.0.0` | `1.0.0` |
| `std-documentation-lifecycle` | `3.1.1` | `3.1.1` |
| `std-ci-workflow` | `7.0.0` | `10.1.0` |
| `std-composer-package` | `7.0.0` | `10.0.0` |
| `std-library-presentation` | `6.0.0` | `7.0.1` |
| `std-package-building` | `4.0.0` | `7.1.1` |
| `std-php-coding-style` | `1.0.2` | `1.0.3` |
| `std-php-runtime-security` | `Not adopted` | `1.0.0` |
| `std-php-source-documentation` | `1.0.0` | `1.0.0` |
| `std-testing` | `3.0.0` | `5.1.0` |

Previously adopted files retaining the same version are byte-identical to their preceding pinned artifacts. Every changed existing file has a different version. New Runtime Security has an Owner-approved bootstrap (`upstream DEC-064`); Public Contract Evolution has its Owner-approved `1.0.0` bootstrap and finalization in upstream PR #210. Upstream version histories and decisions supply the protected/frozen baselines for changed versions, including Adoption `5.0.1`, Package Building `7.1.0`, Composer Package `9.0.0`, CI `10.0.0`, Presentation `7.0.0`, Testing `5.0.0`, and Composer Profile `5.0.0`. Repository Governance Profile `4.0.0` is the conservative Owner-approved composition introduced by upstream PR #203 (commit `a6d80faff3da066ce351a48844cb0f23d7d62641`); it is unchanged since that snapshot. No known frozen-version/content mismatch is present; repository commit changes are not treated as artifact mismatches. All final pinned files are verified byte-for-byte against the exact source snapshot.

Upstream authority evidence: [PR #210 finalization](https://github.com/Maatify-ltd/php-engineering-standards/pull/210#issuecomment-7127402843), [DEC-064](https://github.com/Maatify-ltd/php-engineering-standards/blob/14505abd4e3790a02c0e0830aa3bd273ebbc0e70/docs/decisions/PHP_COMPATIBILITY_RUNTIME_SECURITY_SEPARATION_DECISION.md), and [DEC-065](https://github.com/Maatify-ltd/php-engineering-standards/blob/14505abd4e3790a02c0e0830aa3bd273ebbc0e70/docs/decisions/RELEASE_VERIFICATION_OUTCOME_BASED_SIMPLIFICATION_DECISION.md). Those central records are review inputs, not copied consumer decisions.

## Adoption Validity and Implementation Conformance

`VALID` records completed composition, canonical applicability, pin integrity and reference closure. It is not an assertion that all implementation obligations have passed or that a release is qualified. The [conformance register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md#standards-upgrade-reconciliation) records the required PHP policy/CI, persistence and release-tooling work. Local decisions bind according to their current indexed status; subsequent supersessions are discovered through the Decision Index; this upgrade changes no runtime code, Composer constraint, schema, consumer code or release state.

## Related Records

- [Decision Index](../decisions/DECISIONS_INDEX.md).
- [Standards Conformance Register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md).
- [Standards upgrade issue #2](https://github.com/Maatify-ltd/php-language-core/issues/2).
