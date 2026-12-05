# Architecture: Maatify/LanguageCore

This document describes the architectural boundaries and components of the LanguageCore module.

## 1. Database Schema

The module owns two tables that form the kernel of language identity: `maa_language_core_languages` (canonical
identity, low churn, high referential integrity) and `maa_language_core_language_settings` (UI-specific presentation
attributes, at most one row per language). The columns, keys, defaults, collation and foreign keys are in
[DATABASE.md](DATABASE.md); the definition itself is [`schema/schema.language_core.sql`](schema/schema.language_core.sql).

## 2. Service Layer

### `LanguageManagementService`
The entry point for every change to the registry.
*   **Writes:** Create/Update languages, change settings, set fallbacks, move the sort position. Create and settings updates take the Commands in `Management/Command/`. Each method's order of checks and statements is in the [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md), Failure Handling.
*   **Reads:** none. Reads go through `LanguageRepositoryInterface`, `LanguageSettingsRepositoryInterface`, `LanguageContextQueryInterface` and the Operational Read contracts a Host uses instead of querying the tables: the Consumer API `LanguageDirectoryReaderInterface` (the active languages, the default one and the select list) and the Management read contract `LanguageSearchReaderInterface` (any state: `search`, `count`, `getById`), both returning every row they select (the registry has no declared maximum, DEC-009); `LanguageSearchPageReaderInterface::searchPage` returns one page as the Persistence `PageResultDTO`. Following fallback links is the consumer's job (the package only refuses, when a link is set, one that would close a cycle).
*   **Transactions:** the service opens no transaction of its own; the Host owns them on the shared connection. The one exception is the sort-order move (`updateLanguageSortOrder`, through `maatify/php-persistence`): it joins an open transaction (with a savepoint) and opens its own only when none is open.

## 3. Repositories, Criteria and Exceptions

*   **Contracts** are in `Repository/`: `LanguageRepositoryInterface`, `LanguageSettingsRepositoryInterface`, the read model `LanguageContextQueryInterface` and the Management Operational Read contract `LanguageSearchReaderInterface` and its paged companion `LanguageSearchPageReaderInterface` (`searchPage`, through `maatify/php-persistence`'s `PdoPaginator`).
*   **Consumer API** is in `Consumer/Repository/` (`LanguageDirectoryReaderInterface`) with its PDO implementation in `Consumer/Repository/Pdo/`: only what is valid for consumers: the active languages, the default language chosen among them, and the select list (active languages that have a settings row). There is no `Consumer/Service/`: the four reads are single statements with no orchestration, so a service would only pass them through. Management (`Management/`) holds the use cases that change the registry and the search filters (`Management/Criteria/`); reading a language of any state is `LanguageSearchReaderInterface::getById`.
*   **PDO implementations** sit with their contract: in `Repository/Pdo/` for the repositories, the read model and the Management read contract, and in `Consumer/Repository/Pdo/` for the Consumer API (`PdoLanguageDirectoryReader`). `PdoStatements`, `LanguageRowMapper` and `LanguageDirectorySql` in `Repository/Pdo/` are `@internal` helpers shared by both: statement and error handling, the one place where stored rows become DTOs, and the SQL the two operational readers share.
*   **Criteria:** `LanguageSearchCriteria` (in `Management/Criteria/`) carries the filters and the order (`LanguageSearchOrderEnum`) of a search and validates them when it is built.
*   **Failures** are classes in `Exception/`, all implementing `LanguageCoreExceptionInterface`; `LanguageCoreErrorPolicy` checks that each error code is used under its category. What is raised in each situation and PDO error mode is the table in the Package Reference.

## 4. Data Transfer Objects (DTOs)

Read results are returned as DTOs, all `JsonSerializable`.

*   `LanguageDTO`: a language; the settings fields (`icon`, `direction`) are filled only when the settings row is joined (it has no `sortOrder`). `listActiveForSelect` returns a `LanguageCollectionDTO` of `LanguageDTO` (with `direction` and `icon`, in sort-position order).
*   `LanguageSettingsDTO`: just the settings portion (`direction`, `icon`, `sortOrder`).
*   `LanguageCollectionDTO`: an iterable collection of `LanguageDTO`.
*   `LanguageDirectoryEntryDTO`: a language together with its settings row as `findActiveByCode`, `listActive`, `findDefaultActive` and the Management `search`, `getById` and the entries of `searchPage` return it (`hasSettings()` tells whether the row exists; it also carries `sortOrder`). `listActiveForSelect` does not return it.

## 5. Enums

*   `TextDirectionEnum`: strictly typed `Ltr` or `Rtl` (stored values `ltr` and `rtl`). Enum case names are PascalCase ([DEC-007](docs/decisions/DEC-007-enum-case-names-pascal-case.md)); the string values never change with a name.
*   `LanguageCoreErrorCodeEnum`: the package error codes, grouped by the error category they are allowed under.
*   `LanguageSearchOrderEnum`: the four result orders of `LanguageSearchReaderInterface`.

## 6. Dependencies

*   **Internal:** None. This is a leaf module.
*   **External:** PDO (database), `maatify/exceptions`, and `maatify/php-persistence` for sort-order management (`Maatify\PhpPersistence\Ordering`) and for the paged search (`Maatify\PhpPersistence\Pagination`: `PdoPaginator`, called only by the package; the Host builds the `PageRequest` it passes to `searchPage`). The package requires the Stable `^1.1` range: [DEC-011](docs/decisions/DEC-011-php-persistence-stable-floor.md) supersedes the RC.2 trial pin. This does not authorize a stable release of this package.

## 7. Tests

The package owns its tests (`tests/`, namespace `Maatify\LanguageCore\Tests\`, PHPUnit `^13.4`, PHPStan `^2.3`, php-cs-fixer `^3.95`; configuration `phpunit.xml.dist`: warnings, risky tests, notices, deprecations, PHPUnit notices/warnings/deprecations, incomplete and skipped tests and an empty suite fail the run).

*   **Unit** (`tests/Unit`, `composer test:unit`): isolated logic, no database and no Docker: commands, search criteria, the DTOs (serialized shape, nullable settings fields), the enums and error codes, the exceptions (error code, category, HTTP status, message) and the error policy, the management service against test doubles of the repository interfaces, the repositories' failure semantics against a mocked `PDO` (a Unit test of the failure handling, not database verification), the duplicate-key classification, the schema file contract, the package boundary script, the verification scripts (whitespace, pinned Composer install, orchestration teardown, PHP patch-floor and `require.php` boundary policy) and the structural contract of the CI workflow and of the Composer scripts.
*   **Integration** (`tests/Integration`, `composer test:integration`): a real MariaDB or MySQL only. `scripts/with-integration-db.sh` starts one disposable database through `compose.integration.yaml` (loopback dynamic port, temporary credentials, the image is the parameter `LANGUAGE_CORE_INTEGRATION_DB_IMAGE`, default `mariadb:11.8`; the same definition serves `mysql:8.4`), waits for its health check, runs `scripts/integration-suite.sh` and removes the containers and volumes on success and on failure. The suite runs twice on the same fresh database and then checks that no package table is left. It covers: the management service on real repositories (every write, its exceptions, the sort-order move in its own transaction and inside the caller's, and who refuses a taken code: the service itself before any write, without a previous exception, or the unique key through the repository, after a rejected write and with the driver error as previous exception), the language and settings repositories (stored results, unique code and collation, foreign keys and their ON DELETE rules, the result each update reports, sort positions through `maatify/php-persistence`), the context query, the directory and search readers, the registry having no maximum (a registry far past the former 100 is read whole, `DEC-009`) and the paged search, stored-row validation, error modes, matched-target locks and concurrency, silent-connection ordering, and the schema applied to a database and read back from `information_schema`. Missing Docker, Compose or database fails the run; nothing is skipped.
*   **Schema source:** every Integration test applies `schema/schema.language_core.sql` (and nothing else) to the disposable database before the test and drops the tables after it. `DisposableDatabaseGuard` refuses any connection that is not the disposable instance of the current run (loopback host, fixed database and user, run-token marker database) before the first `DROP`.
*   **Engines:** the Integration suite passes unchanged on MariaDB 11.8 and on MySQL 8.4 (Owner decision [DEC-003](docs/decisions/DEC-003-mysql-and-mariadb-supported-and-verified.md)); `SchemaAppliedToDatabaseIntegrationTest` compares engine-normalized `information_schema` values (integer display widths, `current_timestamp()` / `CURRENT_TIMESTAMP`, quoted defaults and textual `NULL`). The CI matrix runs both engines.
*   **Package CI:** `.github/workflows/ci.yml` (it travels with the package and runs at the root of the extracted repository; GitHub does not run it inside the Host monorepo) runs the package's own entry points rather than inline commands: `composer check:static` (validate, `require.php` boundary, syntax, whitespace, package boundary, PHPStan max, code style, tooling tests), `composer test:unit`, `composer test:integration`, `composer lint:workflows`, `composer verify:consumer` and `composer verify:examples`, with the pinned Composer (`scripts/install-composer.sh`), the PHP patch-floor check (`composer verify:php-floor`: setup-php selects the PHP minor, the script verifies and records the actual patch, which must be at or above the floor and a Stable build, never an Alpha, Beta, RC or development build) and the dependency-policy audit. The lowest-dependencies leg also runs `composer check:static` after resolution. The jobs and the matrix are described in the README (Development, CI).
*   **Coding style** (`composer format:check`, `composer test:tooling`, both inside `composer check:static`): PER Coding Style 3.1 is verified by php-cs-fixer's `@PER-CS3x0` plus `scripts/verify-per-cs-3-1.php` for the 3.1 differences, and the composition is demonstrated by conforming and non-conforming fixtures run through the real `composer format:check` (`tests/Tooling`, `tests/Fixtures/CodingStyle`); details in [docs/verification/CODING_STYLE.md](docs/verification/CODING_STYLE.md).
*   **Consumer Verification Harness** (`tests/Consumer`, `scripts/verify-consumer.sh`, `composer verify:consumer`; the `consumer` job of the workflow is part of the `Package CI gate`): installs a copy of the package root into a throw-away project outside the repository (production dependencies only, authoritative classmap, scrubbed environment) and runs the public API workflow against the disposable database twice from clean states, using the schema file of the installed package. What it proves and its negative controls are listed in the conformance register, row 17.
*   **Examples** (`examples/`, `composer verify:examples`; the `examples` job is part of the `Package CI gate`): every root example runs against a freshly installed schema on the disposable database and refuses a registry that is not empty.
*   **Not covered here:** the Host gate in `composer check:all` and the real run of the workflow on the extracted repository (W7; the register, rows 17 and 18, records what ran in the private rehearsal repository).
