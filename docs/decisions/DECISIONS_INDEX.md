# Decision Index

## Discovery Status

Current discovery surface for the durable engineering decisions of this package. Only choices that are important and hard to reverse get a record; implementation work that follows from the standards is tracked in the [Standards Conformance Register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md).

## Decisions

| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |
|---|---|---|---|---|---|---|---|
| DEC-001 | Package Identity: maatify/php-language-core, Namespace Stays Maatify\LanguageCore | ACTIVE | Package, repository, namespace and table naming | [DEC-001-package-identity.md](DEC-001-package-identity.md) | `composer.json` (W1) | None | None |
| DEC-002 | The Package Owns the Language Registry That Host Tables Reference | ACTIVE | Package boundary / persistence ownership | [DEC-002-registry-ownership.md](DEC-002-registry-ownership.md) | Package Reference (W1) | None | None |
| DEC-003 | The MySQL/MariaDB Claim Is Kept and Both Engines Are Verified in CI | ACTIVE | Supported database engines / CI verification | [DEC-003-mysql-and-mariadb-supported-and-verified.md](DEC-003-mysql-and-mariadb-supported-and-verified.md) | `composer.json`, Package Reference, `compose.integration.yaml`, `.github/workflows/ci.yml` | None | None |
| DEC-004 | The PHP Constraint Follows the Composer Package Standard Literally, Without Forward Eligibility | SUPERSEDED | PHP platform contract | [DEC-004-php-constraint-follows-standard.md](DEC-004-php-constraint-follows-standard.md) | `composer.json` `require.php` | None | DEC-013 |
| DEC-005 | The Repository Is Created on the Maatify-ltd Organization | ACTIVE | Repository identity / homepage and support links | [DEC-005-repository-organization-maatify-ltd.md](DEC-005-repository-organization-maatify-ltd.md) | `composer.json` `homepage`, `support` (change pending Owner authorization) | None | None |
| DEC-006 | `maatify/php-persistence` Stays Pinned at Exactly Release Candidate 1 | SUPERSEDED | Dependency pin | [DEC-006-php-persistence-pinned-at-rc1.md](DEC-006-php-persistence-pinned-at-rc1.md) | `composer.json` `require.maatify/php-persistence` | None | DEC-010 |
| DEC-007 | Enum Case Names Are PascalCase, With the Strict Acronym Reading, and the Public Names Are Renamed Now | ACTIVE | Public enum case names | [DEC-007-enum-case-names-pascal-case.md](DEC-007-enum-case-names-pascal-case.md) | `src/Enum/` (PER Coding Style 3.1 §9) | None | None |
| DEC-008 | No Database-Level Guard for a Language That Is Its Own Fallback; the Guarantee Lives in the Library | ACTIVE | Fallback-link invariants / canonical schema | [DEC-008-no-database-guard-for-fallback-self-reference.md](DEC-008-no-database-guard-for-fallback-self-reference.md) | `linkFallbackUnlessCycle`, `schema/schema.language_core.sql` | None | None |
| DEC-009 | The Registry Has No Declared Maximum; Every Read Is Complete or Paginated | ACTIVE | Registry size contract / list and search reads | [DEC-009-no-declared-registry-maximum.md](DEC-009-no-declared-registry-maximum.md) | List/search read contracts (`LanguageRegistryLimits` was removed in stage S2; the rest is tracked in #1148, wave W8) | Register row 27 (Owner decision 2026-11-17) | None |
| DEC-010 | `maatify/php-persistence` Is Pinned at Exactly Release Candidate 2 | SUPERSEDED | Dependency pin | [DEC-010-php-persistence-pinned-at-rc2.md](DEC-010-php-persistence-pinned-at-rc2.md) | `composer.json` `require.maatify/php-persistence` (package and root) | DEC-006 | DEC-011 |
| DEC-011 | Adopt the Stable php-persistence 1.1 Floor | ACTIVE | Dependency compatibility range | [DEC-011-php-persistence-stable-floor.md](DEC-011-php-persistence-stable-floor.md) | `require.maatify/php-persistence` in package and root | DEC-010 | None |
| DEC-012 | Independent Development and Public Repository Boundary | ACTIVE | Development ownership and public content | [DEC-012-independent-development-and-public-boundary.md](DEC-012-independent-development-and-public-boundary.md) | `AGENTS.md`, metadata, conformance register | None | None |
| DEC-013 | Technical PHP Compatibility With Same-Major Forward Eligibility | ACTIVE | Composer PHP eligibility, technical minimum, test-tool compatibility and runtime security separation | [DEC-013-technical-php-compatibility-and-security-separation.md](DEC-013-technical-php-compatibility-and-security-separation.md) | `composer.json`, PHP policy checks, CI | DEC-004 | None |
