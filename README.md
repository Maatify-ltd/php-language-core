<div align="center">

# LanguageCore

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Release%20Candidate-blue)](CHANGELOG.md) [![Version](https://img.shields.io/badge/Version-1.0.0--rc.1-blue)](https://packagist.org/packages/maatify/php-language-core) [![PHP](https://img.shields.io/badge/PHP-%5E8.4-8892BF)](composer.json) [![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE) [![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-brightgreen)](phpstan.neon)

[![Packagist](https://img.shields.io/badge/Packagist-maatify%2Fphp--language--core-blue)](https://packagist.org/packages/maatify/php-language-core) [![Monthly Downloads](https://img.shields.io/packagist/dm/maatify/php-language-core)](https://packagist.org/packages/maatify/php-language-core/stats) [![Total Downloads](https://img.shields.io/packagist/dt/maatify/php-language-core)](https://packagist.org/packages/maatify/php-language-core/stats) [![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)

[![Usage Guide](https://img.shields.io/badge/Docs-Usage%20Guide-informational)](docs/guides/USAGE_GUIDE.md) [![Examples](https://img.shields.io/badge/Docs-Examples-informational)](examples/) [![Package Reference](https://img.shields.io/badge/Docs-Package%20Reference-informational)](LANGUAGE_CORE_PACKAGE_REFERENCE.md) [![Changelog](https://img.shields.io/badge/Docs-Changelog-informational)](CHANGELOG.md) [![Security Policy](https://img.shields.io/badge/Docs-Security%20Policy-informational)](SECURITY.md) [![Contributing Guide](https://img.shields.io/badge/Docs-Contributing%20Guide-informational)](CONTRIBUTING.md)

Framework-agnostic PHP library for the language registry: language identity, presentation settings and fallback links on MySQL/MariaDB.

</div>

---

## Key Features

- Keep the set of languages your application supports in one place: a unique code per language (at most 16 characters), a display name, a global active flag and an optional fallback link to another language.
- Store each language's presentation settings next to it: text direction (`ltr` or `rtl`), an optional icon and a sort position.
- Change the registry through one Management service with self-validating commands; look languages up and filter them for a list through Operational Read contracts, with explicit, typed failures.
- The registry has no declared maximum: no language is refused because the registry is "full", and no package limit cuts a read off; every whole-set read returns every row it selects. Memory, packet size and other server resources still apply.
- Plain PDO persistence over two tables, no container or framework required. The Host owns authorization, transactions, caching and everything about translations: the package stores no translations.

## Requirements

- PHP `^8.4` with `ext-mbstring`, `ext-pdo` and `ext-pdo_mysql`. This is Composer eligibility; current CI covers Stable PHP 8.4, 8.5 and 8.6, while future eligible minors require their own verification
- A MySQL-protocol database through PDO, verified by this repository's gates on MariaDB 11.8 and MySQL 8.4; other versions are not verified. Use a connection in `PDO::ERRMODE_EXCEPTION`: it is recommended and the examples use it, but the failure contract does not rest on the mode. All three PDO error modes are supported; what reaches you depends on where a failure arose (its provenance), as the failure table in the Package Reference sets out.
- `maatify/exceptions` `^1.0` and `maatify/php-persistence` `^1.2` (Stable 1.2.0 or later within 1.x)
- A qualified database connection for the four matched identity updates and the guarded fallback link: an exact native non-persistent `PDO` (or `Pdo\Mysql`) with the default statement class and **multi-statements disabled at construction** (`new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false])`). A business unit that groups matched updates with other work opens the shared owner's root, `LanguageCoreMatchedMutations::for($pdo)->owner()->newTransaction()`, instead of a raw `beginTransaction()`, which the matched identity updates and the guarded fallback link refuse (`create`, settings `upsert` and the sort-order move keep their own raw-transaction behavior and may be grouped in an ordinary raw scope); see the [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md#matched-updates-and-connection-qualification).

## Installation

`maatify/php-language-core` `1.0.0-rc.1`, the first release candidate of the intended `1.0.0`, is published on [Packagist](https://packagist.org/packages/maatify/php-language-core) with its GitHub distribution; see its [GitHub release](https://github.com/Maatify-ltd/php-language-core/releases/tag/v1.0.0-rc.1) (published 2026-12-16). It is a pre-release: no Stable release line exists yet, and a release candidate is not a supported Stable line (see the [Security Policy](SECURITY.md)). Install this exact version; an unversioned command could resolve a different one:

```bash
composer require maatify/php-language-core:1.0.0-rc.1
```

**Destructive installation — fresh database only.** The schema contains `DROP TABLE IF EXISTS` and removes existing language and settings data. It is not a migration or upgrade. An existing Host must use its own migration; see [Database](DATABASE.md). The package ships no rows: your application creates the languages it needs.

```bash
mysql your_database < schema/schema.language_core.sql
```

## Quick Usage

Use a qualified idle `PDO` with the schema installed, as your own serialized connection (see the Usage Guide [Requirements](docs/guides/USAGE_GUIDE.md#requirements)), and `PDO::ERRMODE_EXCEPTION`. `LanguageManagementService::fromPdo($pdo)` composes the service, and `createLanguage` on it commits the language and its settings on that qualified idle connection; the later `setLanguageActive` is a Basic matched update, outside any raw transaction or retained root:

```php
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;

$service = LanguageManagementService::fromPdo($pdo);
$directory = new PdoLanguageDirectoryReader($pdo);

$id = $service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl)); // returns the new id; the icon defaults to null
$arabic = $directory->findActiveByCode('ar');                                                           // null when no active language has that code

$service->setLanguageActive($id, false);                                                                // a later findActiveByCode('ar') returns null
```

See the [Usage Guide](docs/guides/USAGE_GUIDE.md) for the walkthroughs and the [examples](examples/) for runnable code.

## Public Runtime API

| Contract | Purpose |
|---|---|
| `Management\Service\LanguageManagementService` | Mutations: create, activate, update settings, set or clear a fallback, rename, change the code, move the sort position |
| `Management\Command\CreateLanguageCommand`, `Management\Command\UpdateLanguageSettingsCommand` | Self-validating mutation intents |
| `Consumer\Repository\LanguageDirectoryReaderInterface` | Consumer API: `findActiveById`, `findActiveByCode`, `listActive`, `findDefaultActive`, `listActiveForSelect` (active languages only) |
| `Repository\LanguageSearchPageReaderInterface` | `searchPage`: one page of the same filters, through `maatify/php-persistence`'s `PdoPaginator`, as its `PageResultDTO` |
| `Repository\LanguageSearchReaderInterface`, `Management\Criteria\LanguageSearchCriteria`, `Enum\LanguageSearchOrderEnum` | Management reads of any state: `search` and `count` over the language-side filters (four orders), and `getById` / `getByCode` |
| `Repository\LanguageContextQueryInterface` | Languages joined with their settings |
| `Repository\LanguageRepositoryInterface`, `Repository\LanguageSettingsRepositoryInterface`, the PDO classes `PdoLanguageRepository`, `PdoLanguageSettingsRepository`, `PdoLanguageContextQuery`, `PdoLanguageSearchReader`, `PdoLanguageDirectoryReader` and the owner gate `Repository\Pdo\LanguageCoreMatchedMutations` | Storage contracts, their PDO implementations and the shared matched-mutation owner of a connection; helper classes are `@internal` and not part of the consumer surface |
| `DTO\LanguageDTO`, `LanguageSettingsDTO`, `LanguageCollectionDTO`, `LanguageDirectoryEntryDTO` | Result snapshots, all `JsonSerializable` |
| `Enum\TextDirectionEnum`, `Enum\LanguageCoreErrorCodeEnum` (and `Enum\LanguageSearchOrderEnum` above) | Direction values and the package error codes |
| `Exception\LanguageCoreExceptionInterface`, the concrete failure types, the abstract category bases and `Exception\LanguageCoreErrorPolicy` | The package's domain failures, their catch marker and the error policy (a policy is not an exception) |

The complete inventory and the stable behavioral contract are in the [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md).

## Critical Runtime Behavior

- A language `code` is its identity, stored exactly as supplied and unique under a case-insensitive collation; the Commands and the service accept letters and digits in groups separated by single hyphens (`en`, `ar-EG`) and nothing else. A `fallback_language_id` is only a stored link: the service rejects a language that is its own fallback and a link that would close a cycle of any length, and the package never applies the link.
- `LanguageManagementService::fromPdo($pdo)` runs `createLanguage` in a `PdoTransactionRunner` bound to that connection (no deadlock replay): it commits both rows together, and when the work fails and the rollback is confirmed neither row remains; a failed or unknown transaction control returns no id and the connection goes to its real owner for reconciliation. Use it on an idle or ordinary caller-owned connection, never on one delegated to an active retained root (use the Professional composition there). Inside a raw transaction you opened on the same connection the creation is pending work that joins it and you decide its outcome. A service built with the constructor needs a `$createBoundary` (or `$trustedWork`) for `createLanguage`; without one the creation is refused before any work. The matched updates keep their own settlements. A Host that groups matched updates (alone or with its own raw reads and writes) retains the shared owner's root on a qualified connection; raw creation and the move may instead be grouped in an ordinary raw scope you opened (the matched updates join the root and a raw `beginTransaction()` is refused for them; the root's owner reads the root's receipt, and its settlement belongs to the retained root; see the Usage Guide, *Own the transaction*). `create`, `upsert` and the Ordering move (`updateLanguageSortOrder`) are not matched updates: they keep their own behavior (the move joins a raw open transaction and opens its own only when none is open), and the move is refused on a service composed with the root's trusted work.
- Every operation raises on failure; none hides a failure as `null`, `false`, `0` or an empty result. `null` from a lookup means no row matches that lookup: a Consumer lookup can exclude an inactive language, and the default lookup requires an active root. An empty list means no rows match its filters, not necessarily that the registry is empty.
- The package deletes nothing: there is no delete operation. Deactivating a language is `setLanguageActive`.

## Exception and Error Propagation

Local package exceptions implement `LanguageCoreExceptionInterface` and sit on the `maatify/exceptions` hierarchy (not found, conflict, invalid argument, business rule, system). Shared `maatify/php-persistence` execution exceptions (`OrderingExecutionException`, `PaginationExecutionException`, `MatchedMutationExecutionException`, `TransactionExecutionException`) propagate directly from ordering, paged-search and matched-update operations; they do not carry `LanguageCoreExceptionInterface`. Shared configuration refusals (`InvalidTransactionConfigurationException`) and local package exceptions both inherit the common `MaatifyException` base. What reaches you depends on where a failure arose, not on the PDO error mode: the actual throwable is preserved (a native PDO failure, a Host warning-handler throwable), except the strictly verified duplicate code of a native `create` or of a shared `updateCode` execute, which becomes `LanguageAlreadyExistsException`; the actual shared Persistence exceptions propagate directly; the package's ordinary local helpers raise `LanguageStorageException` for their own returned-failure, unreadable-row and checked-close detections. A lookup that finds nothing returns `null`, which is not a failure. The canonical provenance table, including the Host error handler that can replace a failure under `ERRMODE_WARNING`, is under Failure Handling in the [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md).

## Security and Trust Boundaries

The package performs no authorization, no auditing and no rate limiting: whoever can reach `LanguageManagementService` can change the registry. Gate those calls in your application. Values are bound as PDO parameters, search fragments are matched literally (`%` and `_` are ordinary characters), and an icon is stored as supplied, checked for valid UTF-8 and length (at most 255 characters), and never fetched by the library. Its content and URL scheme are not validated or sanitised; the consumer validates the scheme and escapes it for the rendering context.

Error presentation and diagnostic handling are covered by the [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md#error-display-and-diagnostic-boundaries).

## Examples

Five runnable examples in [`examples/`](examples/) use the production autoload and the public API only: [create and read](examples/01-create-and-read.php), [manage languages](examples/02-manage-languages.php), [search and context](examples/03-search-and-context.php), [handle failures](examples/04-handle-failures.php) and [a caller-owned transaction](examples/05-caller-owned-transaction.php). Run them only against a fresh, disposable database with `schema/schema.language_core.sql` installed separately (destructive, fresh-only) and no concurrent writers: each refuses to run, writing nothing, when the registry already holds rows, and that empty-registry check is an initial preflight, not a concurrency guarantee.

## Documentation

- [Usage Guide](docs/guides/USAGE_GUIDE.md): integration workflows, capability map and boundaries.
- [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md): the stable public and behavioral contract.
- [Architecture](ARCHITECTURE.md) and [Database](DATABASE.md): supporting documents; [the schema](schema/schema.language_core.sql) is the table definition.
- [Changelog](CHANGELOG.md), [Security Policy](SECURITY.md) and [Contributing Guide](CONTRIBUTING.md).

## Quality Status

The package's gates are: PHPStan level `max` (no baseline) over `src`, `tests`, `scripts` and `examples`; php-cs-fixer `@PER-CS3x0` formatting check; unit tests; integration tests on real MariaDB 11.8 and MySQL 8.4 with a residue check; a Consumer Verification Harness that installs the package into a clean project; and a smoke run of every example. These gates run in the standalone [CI workflow](.github/workflows/ci.yml) (PHP 8.4, 8.5 and 8.6; the lowest dependencies are exercised on PHP 8.4) on the exact commit under test, and do not by themselves qualify or publish a release.

The exact historical qualification of `1.0.0-rc.1` is CI run [49799362741](https://github.com/Maatify-ltd/php-language-core/actions/runs/49799362741) on commit `6c1017db754591b8f5f7e274ceefcf08ed81e151`; the present integration of `main` is a separate run. Its external availability from Packagist with the GitHub distribution and its Published Artifact Verification were verified separately and passed (see [issue #3](https://github.com/Maatify-ltd/php-language-core/issues/3)). That is evidence about `1.0.0-rc.1` only, and promises no support or availability beyond it.

## Development

Run these commands from the package root. The [local verification guide](CONTRIBUTING.md#local-verification) gives the prerequisites, separate latest/lowest dependency resolutions and the CI-equivalent command sequences. The Integration suite, the Consumer Verification Harness and the example smoke run need Docker with the Compose plugin; Unit and the static checks do not.

| Command | What it verifies |
|---|---|
| `composer validate --strict` | Composer contract |
| `composer check:static` | Strict validate, PHP constraint boundary, syntax, whitespace, package boundary, PHPStan max, code style |
| `composer verify:php-constraint` | `require.php` preserves the technical compatibility boundaries, independently of security qualification; checks minimum, below-minimum and excluded-minor versions (simulated; no old interpreter is run) |
| `composer verify:php-floor` | The actual Stable PHP interpreter meets the canonical floor of the Runtime Security Standard, or the exact reviewed official evidence for a minor the canonical table does not list; records policy commit/hash, floors and interpreter |
| `composer verify:composer-capability` | Composer 2.10 or newer, needed for the dependency-policy gate |
| `composer verify:package-boundary` | `src/` uses canonical top-level directories and excludes DI, PSR Container, PSR HTTP and Slim symbols; explicit Host symbols are rejected in `src/`, `tests/` and `examples/`, including namespace declarations and scoped aliases |
| `composer lint:php`, `composer check:whitespace` | PHP syntax of the PHP files under `src`, `scripts`, `tests`, `examples` and `.php-cs-fixer.php`; trailing whitespace in the tracked text files of the package, except `LICENSE` |
| `composer lint:workflows` | Pinned, checksum-verified actionlint over every workflow file |
| `composer analyse` | PHPStan level `max` over `src`, `tests`, `scripts` and `examples`, no baseline |
| `composer format:check` | php-cs-fixer dry run (non-mutating, `@PER-CS3x0`); `composer format` applies the same configuration |
| `composer test:unit` | Unit suite (no infrastructure) |
| `composer test:integration` | Integration suite on a real database (runs twice, then a residue check) |
| `composer test` | Complete suite: Unit + Integration; uses the same Integration orchestration as `test:integration` |
| `composer verify:consumer` | Consumer Verification Harness: installs the package into a clean project and runs a workflow on the real database, twice |
| `composer verify:examples` | Runs every root example on a freshly installed schema |
| `composer verify:release-artifact -- --target=<exact SemVer> --sha=<commit> --evidence-dir=<absolute new directory>` | Release Artifact Verification, mechanical component A, on the exact clean commit of a release candidate (for the published `1.0.0-rc.1` use the historical invocation in [Release verification](CONTRIBUTING.md#release-verification), not this command on `main`): builds a `git archive` and a `composer archive`, checks required and prohibited files, byte correspondence to the commit tree, that no repository-development file is distributed and that the path of every relative link in each resolves (anchors are not validated in the archives), and the deterministic facts of the `RP-…` obligations; retains the archives, listings and hashes outside the repository. A mechanical pass is not a Release Artifact Verification pass: the Lead's semantic review is separate |
| `composer verify:published-artifact -- --target=<exact SemVer> --sha=<qualified commit> --tree=<its tree> --evidence=<retained evidence> --acceptance-reference=<recorded acceptance URL> --accepted-evidence-sha256=<digest it names> --evidence-dir=<absolute new directory>` | Published Artifact Verification, to run only after publication, for this package on public Packagist with the GitHub archive (no option chooses another package or channel): it first checks the retained bundle (exact package, target, commit, tree, the policy's required set, both archives and every file hash recomputed from the retained bytes, the result of every component, and the digest the recorded acceptance names), then installs the exact version into a fresh isolated Composer root, proves from Composer's installed metadata that `dist` was used and compares the installed files with the qualified representation. It classifies a content mismatch as a proven fault only from a positively established direct read of the published archive. It needs the network, a development install and PHP's zip extension, and is not part of any CI gate here |

`composer test:integration`, `composer verify:consumer` and `composer verify:examples` share one orchestration (`scripts/with-integration-db.sh`) over one Compose definition (`compose.integration.yaml`): start the database, wait for its health check, run the command with `LANGUAGE_CORE_INTEGRATION_DB_DSN` / `_USER` / `_PASSWORD` / `_RUN_TOKEN` (temporary, per-run, non-production), then tear everything down including volumes, on success and failure; a failed teardown fails the run. The tests, the harness and the example runner refuse to touch any database that is not provably this run's disposable instance (loopback host, `language_core_integration`, user `language_core_it`, and a per-run marker database). Set `LANGUAGE_CORE_INTEGRATION_DB_IMAGE` to run against another engine image (default `mariadb:11.8`; CI also uses `mysql:8.4`).

### CI

`.github/workflows/ci.yml` (standalone, pinned actions, least privilege) runs the same entry points: `Quality` (validate, resolve, platform check, `composer audit --abandoned=fail` on Composer 2.10+, `composer check:static`), `Workflow lint`, `Tests` on seven legs: PHP 8.4 with the latest dependencies on MariaDB 11.8 and on MySQL 8.4, PHP 8.4 with the lowest dependencies on MariaDB 11.8, and PHP 8.5 and 8.6 with the latest dependencies on both, the `Consumer harness` (PHP 8.4 on MariaDB 11.8, PHP 8.6 on MySQL 8.4), the `Examples` smoke run (same two pairs), the `Historical Release Artifact Verification` job (mechanical component A for the published `1.0.0-rc.1`, run by the verifier of a separate checkout of the tag `v1.0.0-rc.1` and bound to its recorded qualified commit `6c1017db754591b8f5f7e274ceefcf08ed81e151`; every reference guard runs before the verifier, the archives and hashes are retained as a workflow artifact named by that commit, and it does not qualify the integration tree under test; a future release target gets its own Release Artifact Verification on its candidate `main` commit), and the stable `Package CI gate` that branch protection should require. Every job that runs PHP verifies the installed PHP patch floor first. Latest jobs remove the root platform emulation in their disposable CI checkout before resolving; the lowest leg retains the declared technical minimum. Each root resolution records the actual Persistence version. Composer eligibility remains separate from verified support and interpreter security. The same historical check runs locally from a separate checkout of the tag; see [Release verification](CONTRIBUTING.md#release-verification). Local runs prove the selected PHP/dependency/engine combination, not release qualification.

## License

This package is proprietary. Obtain written authorization before use by
requesting a free license from [support@maatify.dev](mailto:support@maatify.dev).
Include your organization name, if applicable, and an email address for the person who should
receive security advisories and critical update notices. Maatify Ltd. uses those
details to administer licenses and send those notices. See [LICENSE](LICENSE)
for the terms.

## Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
