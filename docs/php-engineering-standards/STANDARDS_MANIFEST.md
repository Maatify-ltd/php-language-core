# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `9dcad5d50792a52ae3855c3c015efd92e7ecc81c`
- **Adoption Date:** `2026-12-14`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below are exact upstream copies from the recorded Adoption Commit.

- [STANDARDS_ADOPTION_STANDARD_AR.md](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.1.0`
- [COMPOSER_PACKAGE_PROFILE.md](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `6.0.0`
- [REPOSITORY_GOVERNANCE_PROFILE.md](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

The `Pinned Operational Assets Set` below records 23 Operational Assets from the same Adoption Commit: eleven canonical Skills, their eleven matching link-only Claude adapters and one deterministic helper. `independent-base-development`, `host-module-integration` and `external-provider-verification`, with their adapters, are not adopted. No mixed pinning or local edits to upstream content are used.

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `128884b90d195a1e593d1bea92e78f5686e99af55fea0bd4b89dce5731187697` |
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `3d6d2fa486bd1a568e219472d66a3cdfa527d38c23731a51cf5177be115a582c` |
| `skill` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `b9656a02d8bb5ab50a08fade597ac87d65fca4c1d1e56ede6a8690dc9aa0d8e1` |
| `skill` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `138ca28005a1a768b3d6389cf58ed1ee3079f43ff2adb4236eb6db30c2fe88e0` |
| `skill` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `082d32d14b258857070061ec14ac4a38c7d19b94da917c63ee390a9b8e4e322b` |
| `skill` | `.agents/skills/maatify-contract-verification/SKILL.md` | `.agents/skills/maatify-contract-verification/SKILL.md` | `6f7b90059b85dbe17f8c69971e55bfa407b4107725aed2a4b45f8a186c14749f` |
| `skill` | `.agents/skills/maatify-testing-verification/SKILL.md` | `.agents/skills/maatify-testing-verification/SKILL.md` | `0ea05e3527bce426baf31835c792425ae5ff0d72048e3abec4160be333ecbd5d` |
| `skill` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `ce45de90a2fa4080d572c4ac4bcc684d3d72040f0c071e71d62473e1d67948e8` |
| `skill` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `f37db0afb3f5bfd6ccdb404084eb7c3042b0607a2e3ba05f642b697ebe85c299` |
| `skill` | `.agents/skills/maatify-package-development/SKILL.md` | `.agents/skills/maatify-package-development/SKILL.md` | `c23d613341d8d209c54e9e55e982866c9c9470e4c3ddf9c5a93bfc644434444e` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `5c14a650bf7babb708faee1206c0f1a57e60f10cefb1b62a370183a0ec6708e7` |
| `skill` | `.agents/skills/maatify-release-publication/SKILL.md` | `.agents/skills/maatify-release-publication/SKILL.md` | `88cb43ec69bbe23dc85f8d7da9a17e7d9a77986e1dbc3d26609d706309d3ce41` |
| `provider-adapter` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `88cd008ffb0ec0d44e4498edd4a1b00b4f2e728c6247e6a3aae44839f051d2cf` |
| `provider-adapter` | `.claude/skills/maatify-lead-engineering-review/SKILL.md` | `.claude/skills/maatify-lead-engineering-review/SKILL.md` | `e1eec4ebc40f96d54ff5ca9f4c3580111c3e8e92d166b4fe03939ad440ff1a96` |
| `provider-adapter` | `.claude/skills/maatify-engineering-execution/SKILL.md` | `.claude/skills/maatify-engineering-execution/SKILL.md` | `5124f1cd18c7f4d7effc51905552ea160e735d222cdea8c8ffc6bbf41e3925d9` |
| `provider-adapter` | `.claude/skills/maatify-impact-analysis/SKILL.md` | `.claude/skills/maatify-impact-analysis/SKILL.md` | `421d0852b5c24edc2e0d0d708a6e3eed789e34812ec53e5e1f241f58b9053801` |
| `provider-adapter` | `.claude/skills/maatify-contract-verification/SKILL.md` | `.claude/skills/maatify-contract-verification/SKILL.md` | `bdb2354340537f972a6b7350adafcea702b3c02135abf1a9c060b454e65f79e5` |
| `provider-adapter` | `.claude/skills/maatify-testing-verification/SKILL.md` | `.claude/skills/maatify-testing-verification/SKILL.md` | `738e172f1e28d7a98a4c24b1c1ddada202a453e26af14f2b8d5822f6262ce87a` |
| `provider-adapter` | `.claude/skills/maatify-documentation-verification/SKILL.md` | `.claude/skills/maatify-documentation-verification/SKILL.md` | `cb2a300b75ee1c3b3a4db2bd89de6f8280794d1c2fe5909c8e717ea0beae6217` |
| `provider-adapter` | `.claude/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.claude/skills/maatify-standards-adoption-upgrade/SKILL.md` | `7bac4536e1f99433df86fb3112134e91bea408229a5537d754f7aaa316910cdf` |
| `provider-adapter` | `.claude/skills/maatify-package-development/SKILL.md` | `.claude/skills/maatify-package-development/SKILL.md` | `b7faf76cf0ca329804ad57827e7bc1618a81d6139e86bd02c900c5b20dc8951b` |
| `provider-adapter` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `2b305b1215ed21aba83149d199e4f13c0d4859d958f9d9ad4d5b8c6a321d6597` |
| `provider-adapter` | `.claude/skills/maatify-release-publication/SKILL.md` | `.claude/skills/maatify-release-publication/SKILL.md` | `00171c6e755ac4ae47987858dafc7c155a4a0574676230c3db7c17de8c1815f5` |

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `6.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Resolved Applicable Standards Set

The final Stage 2 set contains 13 applicable standards. Excluded candidates are not pinned.

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-github-phase-stack-workflow` | `5.1.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /` |
| `std-ai-collaboration-workflow` | `14.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /` |
| `std-public-contract-evolution` | `1.1.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | `composer-package @ /`; `repository-governance @ /` |
| `std-decision-governance` | `1.1.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /` |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | `composer-package @ /`; `repository-governance @ /` |
| `std-ci-workflow` | `10.2.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /` |
| `std-composer-package` | `10.1.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /` |
| `std-library-presentation` | `7.1.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /` |
| `std-package-building` | `7.2.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /` |
| `std-php-coding-style` | `1.1.0` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /` |
| `std-php-runtime-security` | `1.0.0` | [PHP_RUNTIME_SECURITY_STANDARD.md](standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) | `composer-package @ /` |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /` |
| `std-testing` | `5.2.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /` |

## Resolution Summary

Stage 1 resolves the two active Profiles at the exact Adoption Commit (the Profile files are byte-identical to the previous pin). Both declare `Extends: None`; there are no inherited or unused Profiles. Composer Package contributes 11 direct candidates and Repository Governance contributes five. Documentation Lifecycle and Public Contract Evolution are shared, producing 14 unique candidates. All referenced upstream files and mandatory IDs/versions exist; no inheritance cycle or additional reference is present.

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

The 16 pinned standards files preserve upstream relative layout. Required relative references between applicable standards and control inputs resolve inside this set. The Composer Package Profile retains its Stage 1 reference to the upstream-only external-provider candidate; that structural candidate is verified at the exact commit and is not an applicable-file dependency. Illustrative links inside fenced templates are not local dependencies: Library Presentation uses package-file/URL placeholders, and Public Contract Evolution §8.4 explicitly labels its sample contract/evidence paths hypothetical. No non-applicable Standard is copied as reference support. Two central files named only by conditional references of the adopted Skills are not pinned: `STANDARD_VERSIONING_POLICY_AR.md` (a central governance policy outside the adoption set, Adoption §3.B) and the External Provider Verification Standard (excluded in Stage 2). Neither is an applicable-file dependency, and neither imposes a loading condition on this package. Central versioning policies referenced by filename are not added to the adoption set.

### Upgrade and version integrity

The upgrade moves the adoption from `14505abd4e3790a02c0e0830aa3bd273ebbc0e70` to `9dcad5d50792a52ae3855c3c015efd92e7ecc81c` (central tree `c4f5d29fbf6b07369fd0db5e0ac1011b4af0273c`), the central reconciliation selected for [issue #18](https://github.com/Maatify-ltd/php-language-core/issues/18). Both Profiles and three Standards are byte-identical between the two snapshots and are not replaced; the other 11 pinned files change. Normal engineering tasks use this local snapshot; they do not float with upstream.

| Artifact ID | Previous adopted version | Adopted version |
|---|---|---|
| `std-standards-adoption` | `5.0.2` | `5.1.0` |
| `composer-package` | `6.0.0` | `6.0.0` |
| `repository-governance` | `4.0.0` | `4.0.0` |
| `std-github-phase-stack-workflow` | `5.0.0` | `5.1.0` |
| `std-ai-collaboration-workflow` | `13.0.0` | `14.0.0` |
| `std-public-contract-evolution` | `1.0.0` | `1.1.0` |
| `std-decision-governance` | `1.0.0` | `1.1.0` |
| `std-documentation-lifecycle` | `3.1.1` | `3.1.1` |
| `std-ci-workflow` | `10.1.0` | `10.2.0` |
| `std-composer-package` | `10.0.0` | `10.1.0` |
| `std-library-presentation` | `7.0.1` | `7.1.0` |
| `std-package-building` | `7.1.1` | `7.2.0` |
| `std-php-coding-style` | `1.0.3` | `1.1.0` |
| `std-php-runtime-security` | `1.0.0` | `1.0.0` |
| `std-php-source-documentation` | `1.0.0` | `1.0.0` |
| `std-testing` | `5.1.0` | `5.2.0` |

Every changed file has a different version; files that keep their version are byte-identical to the previous pin. For ten of the eleven changed files the artifact's own version history cites the exact blob previously pinned here as its Frozen Version Baseline or protected identity. PHP Coding Style `1.1.0` has no in-file version history; its transition is the central Owner decision DEC-067 (central issue #236, PR #246; central #223 records closure of the earlier verifier direction). No frozen-version/content mismatch is found, and no Freeze, Finalization or completion of the adoption is claimed before acceptance and merge. All final pinned files are verified byte-for-byte against the exact source snapshot.

## Adoption Validity and Implementation Conformance

`VALID` records completed composition, canonical applicability, pin integrity and reference closure. It is not an assertion that all implementation obligations have passed or that a release is qualified. The [conformance register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md) records the remaining work. Local decisions bind according to their current indexed status; subsequent supersessions are discovered through the Decision Index; this upgrade changes no runtime code, Composer dependency, schema, consumer code or release state.

## Related Records

- [Decision Index](../decisions/DECISIONS_INDEX.md).
- [Standards Conformance Register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md).
- [Standards upgrade issue #18](https://github.com/Maatify-ltd/php-language-core/issues/18).
