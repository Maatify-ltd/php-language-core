# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Single-language reads by id and by code on every reading contract ([#21](https://github.com/Maatify-ltd/php-language-core/issues/21)): `LanguageDirectoryReaderInterface::findActiveById`, `LanguageSearchReaderInterface::getByCode`, `LanguageContextQueryInterface::getByCodeWithContext`, `LanguageSettingsRepositoryInterface::getByLanguageCode` and `LanguageRepositoryInterface::getByCodeForUpdate`, each with the scope and result type of its existing counterpart. Implementers of these interfaces must add the new methods.
- `LanguageSearchCriteria` takes an optional `codes` list (last constructor parameter) for `search`, `count` and `searchPage`: a language matches any listed code under the column collation, combined with AND with the other filters; a list beyond the native parameter budget is bound as one JSON array without changing its values or comparison.

## [1.0.0-rc.1]

First release candidate of the intended `1.0.0`. It is being prepared and is not published.

### Added

- Management API: `LanguageManagementService` creates a language together with its settings and next sort position (`LanguageManagementService::fromPdo($pdo)` runs the creation in one transaction on that connection; a custom composition supplies a `$createBoundary` or `$trustedWork`), activates or deactivates it, updates its settings, name and code, sets or clears its fallback link, and moves its sort position through `maatify/php-persistence`. `CreateLanguageCommand` (the icon defaults to `null`) and `UpdateLanguageSettingsCommand` validate their input when built.
- Operational Read: `LanguageDirectoryReaderInterface` (`findActiveByCode`, `listActive`, `findDefaultActive`, `listActiveForSelect`), `LanguageSearchReaderInterface` with `LanguageSearchCriteria` and `LanguageSearchOrderEnum` (`getById`, `search`, `count`), and `LanguageContextQueryInterface` (languages joined with their settings).
- Paged search: `LanguageSearchPageReaderInterface::searchPage` via `PdoPaginator` returns `maatify/php-persistence`'s own `PageResultDTO`. `LanguageSearchReaderInterface` and `LanguageSearchPageReaderInterface` are separate contracts; implementers of `LanguageSearchReaderInterface` do not implement `searchPage`.
- Persistence: `PdoLanguageRepository`, `PdoLanguageSettingsRepository`, `PdoLanguageContextQuery`, `PdoLanguageDirectoryReader` and `PdoLanguageSearchReader` over the `maa_language_core_languages` and `maa_language_core_language_settings` tables, with the MySQL/MariaDB schema in `schema/schema.language_core.sql` (no seed rows). Requires `maatify/php-persistence ^1.2`.
- Shared matched-mutation owner (`LanguageCoreMatchedMutations::for($pdo)->owner()`): the five matched updates use a settled locking lookup; connection must be qualified (exact native non-persistent `PDO`, multi-statements disabled, stable session). A Host retaining multiple operations in one root uses `newTransaction()` with optional `$trustedWork` on `LanguageManagementService`; `updateLanguageSortOrder` is refused within `$trustedWork`.
- Read models: `LanguageDTO`, `LanguageSettingsDTO`, `LanguageCollectionDTO` and `LanguageDirectoryEntryDTO`, all `JsonSerializable`; `TextDirectionEnum` and `LanguageCoreErrorCodeEnum`.
- Exceptions on `maatify/exceptions`, marked by `LanguageCoreExceptionInterface`; failures are raised, never returned as `null`, `false` or an empty result.
- Documentation: README, Package Reference, Usage Guide, five runnable examples, `llms.txt`, security policy, contributing guide and code of conduct.
- Verification: Unit and real-database Integration suites on MariaDB 11.8 and MySQL 8.4, a Consumer Verification Harness, example smoke execution, PHPStan level max, php-cs-fixer `@PER-CS3x0` formatting check and a standalone CI workflow.
