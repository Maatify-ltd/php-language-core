# PHP Compatibility and Runtime Security

## Current boundaries

The Owner approved `require.php: ^8.4` and `config.platform.php: 8.4.0` in [DEC-013](../decisions/DEC-013-technical-php-compatibility-and-security-separation.md), superseding DEC-004. This is technical installation eligibility from PHP 8.4 through PHP 8, including forward minors; it does not certify any patch or minor as secure or verified-supported. PHP 9 is excluded. Do not add artificial minor caps to stand in for missing qualification.

The runtime baseline and runtime dependency manifests (`maatify/php-persistence` 1.1.0 `^8.4`, `maatify/exceptions` 1.1.0 `^8.2`) do not establish the historical per-minor patch minima. PHPUnit 13 has a separate `>=8.4.1` prerequisite. The approved dev constraint `^12.5 || ^13.4` permits PHPUnit 12.5 in lowest resolution at technical platform 8.4.0, while latest resolution uses the compatible PHPUnit 13 line. All relevant behavioral/static checks must pass on both resolved graphs; a resolution result alone is insufficient proof.

## Verification

- `composer verify:php-constraint` simulates the approved DEC-013 technical boundaries with Composer semantics. It does not execute an old interpreter or certify security.
- `composer verify:php-floor` runs before Composer/package checks. It validates the implementation floors against the locally pinned PHP Runtime Security Standard, rejects missing or inconsistent policy identity/table data, and records the standard version, Adoption Commit, raw-source SHA-256, configured floors and actual interpreter. Below-floor, prerelease, unreviewed-patch, unknown-minor and unreadable/mismatched interpreter identities fail closed. The explicit reviewed PHP 8.6.0 branch basis below is separate from the canonical floor table. An unknown minor requires official branch security evidence and reviewed qualification before it can be enabled.
- Latest-compatible jobs remove `config.platform.php` in the ephemeral CI checkout before `composer update`, exposing the effective actual PHP platform. The lowest leg retains the declared technical minimum and `--prefer-lowest --prefer-stable`. All retain real `composer check-platform-reqs`, record the actual Persistence version, and run their applicable behavioral/static checks.
- The clean Consumer Harness resolves the package from its own root without platform emulation inherited from the dependency. Its independent consumption and real-service checks remain required.

The canonical security table remains in the pinned [Runtime Security Standard](../php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md); this document does not define another floor table. Normal checks use that local pin without a network refresh. Release qualification, authorization and publication still require the standard's policy-freshness reconciliation and exact-candidate evidence; CI green alone is not Release Acceptance.

## Stable PHP 8.6 branch evidence

PHP 8.6.0 was officially released on 19 November 2026 and is an actively supported branch. The pinned canonical floor table does not contain 8.6. Under its absent-minor rule, [the reviewed official metadata](php-8.6-security.json) records the release, support and ChangeLog sources and the full 83-advisory / 282-range published `php/php-src` advisory snapshot examined on 2026-12-05. Composer Semver screening finds no range matching 8.6.0. This is branch-specific point-in-time evidence, not an inference from version ordering, an assurance against undisclosed issues, or a new canonical numeric floor.

The dependency-free interpreter guard accepts the exact reviewed Stable patch 8.6.0 and records the evidence file hash before package checks. An unreviewed 8.6 patch or an unknown minor fails qualification until its actual patch and official evidence are reconciled; its Composer installation eligibility is not narrowed. Unit checks independently validate the complete retained ranges against the reviewed patch. Reassess official current evidence at every release qualification boundary; an old snapshot is not a permanent freshness claim.

### Reviewed snapshot identity and source parity

Before any qualifying package check, the dependency-free guard binds the exact PHP 8.6.0 basis to SHA-256 `bda74b4c90cef82e4ce3c794e77e237de5858bea5aadcda23c5b375b5d0ac1e5`. Counter-consistent truncation and inserted matching ranges are unreviewed content and fail before Composer or the consumer/examples workflow. A new reviewed snapshot requires deliberate implementation/evidence reconciliation; no per-job network fetch is introduced.

The source was observed through the official `php/php-src` public advisory API on 2026-12-05 using `gh api 'repos/php/php-src/security-advisories?per_page=100'`, retaining GHSA ID, publication timestamp and every vulnerable-version range. The 83-record / 282-range projection matches the retained file's advisory array exactly, including order. Canonical compact JSON with sorted object keys has SHA-256 `435d9b0b97e440d21be8a662defae2a5af8466249b222e7b9746ebc5fb1af31e` for both projections. The original observed API projection was used for this comparison, not reconstructed from the retained evidence. No independent access by a different reviewer is implied. Official URLs and the reviewed patch remain recorded in the evidence file.
