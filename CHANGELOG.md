# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `LanguageManagementService::fromPdo($pdo)`: Basic composition that makes `createLanguage` atomic (the identity row and its settings row are stored together or not at all) through a `PdoTransactionRunner` bound to the same connection, without deadlock replay. A service built with the constructor accepts a `$createBoundary` for custom compositions.

### Changed

- `CreateLanguageCommand::$icon` defaults to `null`.
- `createLanguage` on a service with neither a creation boundary nor trusted work raises `InvalidTransactionConfigurationException` before any work, instead of running non-atomically.

## [1.0.0-rc.1]

First release candidate of the intended `1.0.0`. It is being prepared and is not published.

### Added

- Management API: `LanguageManagementService` creates a language together with its settings and next sort position, activates or deactivates it, updates its settings, name and code, sets or clears its fallback link, and moves its sort position through `maatify/php-persistence`. `CreateLanguageCommand` and `UpdateLanguageSettingsCommand` validate their input when built.
- Operational Read: `LanguageDirectoryReaderInterface` (`findActiveByCode`, `listActive`, `findDefaultActive`, `listActiveForSelect`), `LanguageSearchReaderInterface` with `LanguageSearchCriteria` and `LanguageSearchOrderEnum` (`getById`, `search`, `count`), and `LanguageContextQueryInterface` (languages joined with their settings).
- Paged search: `LanguageSearchPageReaderInterface::searchPage` via `PdoPaginator` returns `maatify/php-persistence`'s own `PageResultDTO`. `LanguageSearchReaderInterface` and `LanguageSearchPageReaderInterface` are separate contracts; implementers of `LanguageSearchReaderInterface` do not implement `searchPage`.
- Persistence: `PdoLanguageRepository`, `PdoLanguageSettingsRepository`, `PdoLanguageContextQuery`, `PdoLanguageDirectoryReader` and `PdoLanguageSearchReader` over the `maa_language_core_languages` and `maa_language_core_language_settings` tables, with the MySQL/MariaDB schema in `schema/schema.language_core.sql` (no seed rows). Requires `maatify/php-persistence ^1.2`.
- Shared matched-mutation owner (`LanguageCoreMatchedMutations::for($pdo)->owner()`): the eight matched updates use a settled locking lookup; connection must be qualified (exact native non-persistent `PDO`, multi-statements disabled, stable session). A Host retaining multiple operations in one root uses `newTransaction()` with optional `$trustedWork` on `LanguageManagementService`; `updateLanguageSortOrder` is refused within `$trustedWork`.
- Read models: `LanguageDTO`, `LanguageSettingsDTO`, `LanguageCollectionDTO` and `LanguageDirectoryEntryDTO`, all `JsonSerializable`; `TextDirectionEnum` and `LanguageCoreErrorCodeEnum`.
- Exceptions on `maatify/exceptions`, marked by `LanguageCoreExceptionInterface`; failures are raised, never returned as `null`, `false` or an empty result.
- Documentation: README, Package Reference, Usage Guide, five runnable examples, `llms.txt`, security policy, contributing guide and code of conduct.
- Verification: Unit and real-database Integration suites on MariaDB 11.8 and MySQL 8.4, a Consumer Verification Harness, example smoke execution, PHPStan level max, PHP-FIG PER Coding Style 3.1 verification and a standalone CI workflow.
