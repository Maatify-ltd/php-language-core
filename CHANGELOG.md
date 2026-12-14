# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- **E22-01** `LanguageAlreadyExistsException` now preserves its own CONFLICT/409 category and HTTP status when its `$previous` exception is an `ApiAwareExceptionInterface` with a higher severity (such as `MatchedMutationExecutionException`). A new `LanguageAlreadyExistsEscalationPolicy` noop policy is supplied to prevent the shared `DefaultEscalationPolicy` from escalating the category.
- **E22-02** `LanguageCoreErrorPolicy::validate()` now raises `LanguageCoreErrorPolicyException` (SYSTEM/500, error code `LANGUAGE_ERROR_POLICY_INVALID`) instead of a bare `LogicException` when an error code / category pair is refused. The new exception implements `LanguageCoreExceptionInterface` and uses the standard package hierarchy.
- **E22-03** `PdoLanguageSettingsRepository::moveSortOrder()` and `getNextSortOrder()` no longer wrap `OrderingExecutionException` / `TransactionExecutionException` in `LanguageStorageException`. The library exception propagates directly to the caller. `PdoLanguageSearchReader::searchPage()` no longer wraps `PaginationExecutionException` in `LanguageStorageException`; it too propagates directly. `PdoMatchedUpdate::translate()` and `executeTranslated()` are removed; callers decide what to throw from the library exception directly.

## [1.0.0-rc.1]

First release candidate of the intended `1.0.0`. It is being prepared and is not published.

### Added

- Management API: `LanguageManagementService` creates a language together with its settings and next sort position (`LanguageManagementService::fromPdo($pdo)` runs the creation in one transaction on that connection; a custom composition supplies a `$createBoundary` or `$trustedWork`), activates or deactivates it, updates its settings, name and code, sets or clears its fallback link, and moves its sort position through `maatify/php-persistence`. `CreateLanguageCommand` (the icon defaults to `null`) and `UpdateLanguageSettingsCommand` validate their input when built.
- Operational Read: `LanguageDirectoryReaderInterface` (`findActiveByCode`, `findActiveById`, `listActive`, `findDefaultActive`, `listActiveForSelect`), `LanguageSearchReaderInterface` with `LanguageSearchCriteria` and `LanguageSearchOrderEnum` (`getById`, `getByCode`, `search`, `count`), and `LanguageContextQueryInterface` (languages joined with their settings, one language by `getByIdWithContext` or `getByCodeWithContext`). Every reading contract reads one language by id and by code with the same scope and result. `LanguageSearchCriteria` filters by a list of ids and a list of `codes` (any listed code matches under the code column's collation), AND-ed with the other filters; a list beyond the native parameter budget is bound as one JSON array without changing its values or comparison.
- Paged search: `LanguageSearchPageReaderInterface::searchPage` via `PdoPaginator` returns `maatify/php-persistence`'s own `PageResultDTO`. `LanguageSearchReaderInterface` and `LanguageSearchPageReaderInterface` are separate contracts; implementers of `LanguageSearchReaderInterface` do not implement `searchPage`.
- Persistence: `PdoLanguageRepository`, `PdoLanguageSettingsRepository`, `PdoLanguageContextQuery`, `PdoLanguageDirectoryReader` and `PdoLanguageSearchReader` over the `maa_language_core_languages` and `maa_language_core_language_settings` tables, with the MySQL/MariaDB schema in `schema/schema.language_core.sql` (no seed rows). Settings are read by language id or code (`getByLanguageId`, `getByLanguageCode`); a language row is read by id or code, and locked inside the caller's transaction by `getByIdForUpdate` or `getByCodeForUpdate`. Requires `maatify/php-persistence ^1.2`.
- Shared matched-mutation owner (`LanguageCoreMatchedMutations::for($pdo)->owner()`): the five matched updates use a settled locking lookup; connection must be qualified (exact native non-persistent `PDO`, multi-statements disabled, stable session). A Host retaining multiple operations in one root uses `newTransaction()` with optional `$trustedWork` on `LanguageManagementService`; `updateLanguageSortOrder` is refused within `$trustedWork`.
- Read models: `LanguageDTO`, `LanguageSettingsDTO`, `LanguageCollectionDTO` and `LanguageDirectoryEntryDTO`, all `JsonSerializable`; `TextDirectionEnum` and `LanguageCoreErrorCodeEnum`.
- Exceptions on `maatify/exceptions`, marked by `LanguageCoreExceptionInterface`; failures are raised, never returned as `null`, `false` or an empty result.
- Documentation: README, Package Reference, Usage Guide, five runnable examples, `llms.txt`, security policy, contributing guide and code of conduct.
- Verification: Unit and real-database Integration suites on MariaDB 11.8 and MySQL 8.4, a Consumer Verification Harness, example smoke execution, PHPStan level max, php-cs-fixer `@PER-CS3x0` formatting check and a standalone CI workflow.
