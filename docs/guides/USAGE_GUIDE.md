# Usage Guide

How to use `maatify/php-language-core` from an application. The stable contract is the [Package Reference](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md); this guide shows the workflows. The package is in development and is not published yet; it targets the release candidate `1.0.0-rc.1`.

## When to use this package

Use it when your application needs an authoritative registry of languages (for example `en`, `ar`, `fr-CA`) with a presentation setting per language (text direction, icon, sort position), a switch that turns a language on or off, and an optional fallback link from a regional language to a base language. Your application reads the set to build language pickers and to resolve a language code, and changes it through guarded management operations.

## Requirements

- PHP `^8.4` with `ext-mbstring`, `ext-pdo` and `ext-pdo_mysql`
- A MySQL-protocol database through PDO (verified on MariaDB 11.8 and MySQL 8.4) and, recommended, a connection that uses `PDO::ERRMODE_EXCEPTION` (the other PDO error modes are supported: a failed statement is then a `LanguageStorageException`, except that in `ERRMODE_WARNING` a Host error handler that turns warnings into exceptions supplies the exception itself)
- `maatify/exceptions` `^1.0` and `maatify/php-persistence` `^1.2` (Stable 1.2.0 or later within 1.x)
- A qualified connection for the update operations: an exact native non-persistent `PDO` with the default statement class and multi-statements disabled at construction, `new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false])`. Install the schema file from a separate connection (it is a multi-statement script). Every example uses this connection.

**Destructive installation — fresh database only.** The schema contains `DROP TABLE IF EXISTS` and removes existing language and settings data. It is not a migration or upgrade. An existing Host must use its own migration; see [Database](../../DATABASE.md).

```bash
mysql your_database < schema/schema.language_core.sql
```

## Non-goals

- No translations: the package stores no translation keys or values, and does not negotiate locales or read request headers.
- No fallback resolution: a fallback is a stored link; `setFallbackLanguage` refuses a link that would close a cycle of any length (a language as its own fallback included), but the package never follows or resolves chains when reading, and cycles stored outside the service are not repaired, so a consumer that follows links should still bound its walk.
- No authorization, auditing, rate limiting, routes or UI around the management operations, and no container or framework bindings.
- No deletion: the package has no delete operation, and no declared registry maximum (DEC-009): every whole-set read returns the whole set. A list that must not load the whole match pages the search with `LanguageSearchPageReaderInterface::searchPage` (below).
- No transaction around multi-step mutations: `createLanguage` and the other multi-step mutations open no transaction of their own, so the Host opens the shared owner's root when several must succeed together (see [Own the transaction](#own-the-transaction)). The one exception is the sort-order move, which joins an open transaction (with a savepoint) and opens its own only when none is open. That move is the Ordering engine's `updateLanguageSortOrder`, not a matched update, and a service composed with the root's `hostWork` refuses it (see [Own the transaction](#own-the-transaction)).

## Capability map

| Capability | Walkthrough | Example |
|---|---|---|
| Install the schema and create languages | [Create a language](#create-a-language) | [01-create-and-read.php](../../examples/01-create-and-read.php) |
| Look a language up by id or code, list the active ones, find the default | [Read languages](#read-languages) | [01-create-and-read.php](../../examples/01-create-and-read.php) |
| Activate, rename, re-code, change settings, set a fallback, reorder | [Change a language](#change-a-language) | [02-manage-languages.php](../../examples/02-manage-languages.php) |
| Filter, order, count and page languages; read languages with their settings | [Search and list languages](#search-and-list-languages) | [03-search-and-context.php](../../examples/03-search-and-context.php) |
| Catch the package's failures | [Handle failures](#handle-failures) | [04-handle-failures.php](../../examples/04-handle-failures.php) |
| Keep several mutations atomic in one business unit | [Own the transaction](#own-the-transaction) | [05-caller-owned-transaction.php](../../examples/05-caller-owned-transaction.php) |

Every walkthrough below follows the path `Input → Public Call → Result → Boundary`.

## Create a language

- **Input:** an empty or existing database with `schema/schema.language_core.sql` installed, and a `CreateLanguageCommand`: `name` (valid UTF-8, not blank (a value made only of invisible characters is rejected), at most 64 characters), `code` (valid UTF-8, non-empty, without surrounding whitespace, at most 16 characters, ASCII letters and digits in groups separated by single hyphens such as `en` or `ar-EG`, the case kept), `direction` (`TextDirectionEnum::Ltr` or `Rtl`), `icon` (valid UTF-8, at most 255 characters or `null`; content and scheme are not sanitised), `isActive` (default `true`) and `fallbackLanguageId` (`null` or a positive id).
- **Public call:** build the service once over `PdoLanguageRepository` and `PdoLanguageSettingsRepository`, then `LanguageManagementService::createLanguage($command)`.
- **Result:** the new language id. The identity row and its settings row exist; the settings INSERT uses the next sort position (`1` for the first language). If another request initialized or moved the settings first, that position is preserved.
- **Boundary:** an invalid command raises `LanguageCoreInvalidArgumentException` when it is built. A code that already exists (compared case-insensitively) raises `LanguageAlreadyExistsException`, an unknown fallback id raises `LanguageNotFoundException`, and nothing is written in either case. The creation runs as several statements and the service opens no transaction: if a later statement fails in autocommit mode, the identity row stays (see [Own the transaction](#own-the-transaction)). The registry has no declared maximum: a language is never refused because the registry already holds many.

See [example 01](../../examples/01-create-and-read.php).

## Read languages

- **Input:** an id or a language code. Build `PdoLanguageDirectoryReader` (the Consumer API) over your connection for the active languages, and `PdoLanguageSearchReader` for a language of any state by id.
- **Public call:** `PdoLanguageSearchReader::getById` (active or not), `findActiveByCode` (active only), `listActive` (ordered by id), `findDefaultActive` (the active language with no fallback and the smallest id).
- **Result:** a `LanguageDirectoryEntryDTO` (or a list of them) that carries the language and its settings row when there is one, or `null` when nothing matches.
- **Boundary:** `null` means no row matches the lookup, never a failure: `findActiveByCode` also returns it for an inactive language, and `findDefaultActive` when there is no active root (a language without a fallback). An empty list means no rows match its filters, not that the table must be empty. An id below 1 or an empty code finds nothing without a query. In an entry, `direction`, `sortOrder` and `icon` are `null` when the language has no settings row; use `hasSettings()` to tell (an icon is also `null` when none is stored, and an empty icon is normalized to `null`). `listActive` returns every active language, never a truncated list; inactive languages are not in it.

See [example 01](../../examples/01-create-and-read.php).

## Change a language

- **Input:** a language id and the new value, or an `UpdateLanguageSettingsCommand` (`languageId`, `direction`, `icon`).
- **Public call:** `setLanguageActive`, `updateLanguageSettings`, `updateLanguageName`, `updateLanguageCode`, `setFallbackLanguage`, `clearFallbackLanguage` and `updateLanguageSortOrder` on `LanguageManagementService`.
- **Result:** `void` on successful completion under the operation's contract; a no-op is a valid success. This does not guarantee a changed row or a later-read snapshot. The matched updates decide their target with a settled locking lookup before any UPDATE, so a concurrent insert can no longer turn a zero-row update into a false success (the former F07); the fix is under review in [#1](https://github.com/Maatify-ltd/php-language-core/issues/1) and these updates need a qualified connection (see [Matched updates and connection qualification](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md#matched-updates-and-connection-qualification)). `updateLanguageSortOrder` moves the language to the position and shifts the languages between the old and the new position by one; a position above the last one is limited to the last position.
- **Boundary:** a service method that takes a language id raises `LanguageNotFoundException` for an id below 1 (before any storage call), for an unknown language, and, for activation, rename, code, fallback and sort-order changes, when the write reports no matching target; `updateLanguageSettings` reports a missing language at its lookup but raises `LanguageUpdateFailedException` when settings upsert returns `false`. `UpdateLanguageSettingsCommand` instead raises `LanguageCoreInvalidArgumentException` when it is built with an id below 1 or an icon that is not valid UTF-8 or is over 255 characters, before the service is called. A language cannot be its own fallback, and a link that would close a fallback cycle of any length is refused (`LanguageInvalidFallbackException`, nothing written); the walk and the write run one fallback change at a time, so two concurrent changes cannot close a cycle between them (details in the Package Reference). A name or code that is not valid UTF-8, a blank or over-long name, or a blank, padded, over-long or badly formed code (not letters and digits in hyphen-separated groups) raises `LanguageCoreInvalidArgumentException`; a code that belongs to another language raises `LanguageAlreadyExistsException`. An update that changes no value is not a failure. Changing a code does not touch translations stored under the old code: re-keying them is the Host's job. Settings are replaced as a whole, so passing `icon: null` clears the icon. The sort-order operations run in every PDO error mode: a failed statement is the connection's `PDOException` in `ERRMODE_EXCEPTION` and a `LanguageStorageException` in the other modes.

See [example 02](../../examples/02-manage-languages.php).

## Search and list languages

- **Input:** a `LanguageSearchCriteria` (ids, exact `code`, `codeContains`, `nameContains`, free `text`, `isActive`, `direction`, `requireSettings`, an order), or an id or code for the joined read model.
- **Public call:** `PdoLanguageSearchReader::search($criteria)` and `count($criteria)`, and `searchPage($criteria, new PageRequest(page: 2, perPage: 50, sortBy: 'name', sortDirection: 'DESC'))` for one page; `PdoLanguageContextQuery` (`getByIdWithContext`, `getByCodeWithContext`, `listAllWithContext`, `listActiveWithContext`).
- **Result:** a list of `LanguageDirectoryEntryDTO`, ordered by `LanguageSearchOrderEnum` (`ById` by default, `ByCode`, `BySortOrderThenId`, `BySortOrderThenName`; each ends with `id`), a count, a `PageResultDTO<LanguageDirectoryEntryDTO>` from `searchPage` (page shape below), or `LanguageDTO` / `LanguageCollectionDTO` snapshots that serialize to camelCase JSON.
- **Boundary:** the supplied filters combine with AND. Fragments are literal (`%` and `_` are ordinary characters), and what a fragment matches follows the column collation. An empty string, an id below 1 raises `LanguageCoreInvalidArgumentException` when the criteria are built. A language without a settings row never matches a `direction` filter and sorts last in the joined reads and in the two sort-position orders. There is no declared maximum: `search`, `listAllWithContext` and `listActiveWithContext` return every row they select, and `count` is only a number. `searchPage` returns `maatify/php-persistence`'s `PageResultDTO` of `LanguageDirectoryEntryDTO` (`data`, `page`, `perPage`, `total`, `filtered`, `totalPages`, `hasNext`, `hasPrevious`): the paginator normalizes the request (page size default 20, at most 200; a page past the last returns to the first), the sort keys are `id`, `code`, `name`, `sort_order` and `is_active` (the sort key and the sort direction fall back independently: an unknown key is `sort_order`, an unreadable direction is ascending), a sort by another key ends with `id` ascending and a sort by `id` follows the chosen direction alone, and `LanguageSearchCriteria::$order` does not apply to a page.

See [example 03](../../examples/03-search-and-context.php): the four-language fixture pages active languages by code ascending with `perPage: 2`, returning `ar,de` then `en`. Both pages verify registry total `4`, filtered total `3`, two pages, the requested page/size and navigation flags.

## Handle failures

- **Input:** any call above that can fail.
- **Public call:** catch `LanguageCoreExceptionInterface` for any failure the package raises on purpose, or a concrete type: `LanguageNotFoundException`, `LanguageAlreadyExistsException`, `LanguageInvalidFallbackException`, `LanguageCoreInvalidArgumentException`, `LanguageUpdateFailedException`, `LanguageCreateFailedException`, `LanguageStorageException`. The concrete package exceptions inherit `Maatify\Exceptions\Exception\MaatifyException`; after narrowing to that base, use `getErrorCode()->getValue()` to obtain the code string. Most use `LanguageCoreErrorCodeEnum` (for example `LANGUAGE_NOT_FOUND`); `LanguageCoreInvalidArgumentException` uses `INVALID_ARGUMENT` from the shared `Maatify\Exceptions\Enum\ErrorCodeEnum`. The catch marker declares no error-code methods. See the canonical [Package Reference](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md#failure-handling).
- **Result:** a typed exception on the `maatify/exceptions` hierarchy.
- **Boundary:** a duplicate code (driver 1062) on create or code change becomes `LanguageAlreadyExistsException` in all three PDO error modes. It retains the driver's error as its cause: the thrown `PDOException` in exception mode, or a `PDOException` built from driver error information for a statement that failed without throwing. Other database errors (such as a foreign key, lock timeout or deadlock) follow the mode-specific table: the connection's `PDOException` in `ERRMODE_EXCEPTION`, or `LanguageStorageException` in silent/warning mode, with the library-specific causes described in the reference. A Host warning handler can throw before conversion or wrapping in `ERRMODE_WARNING`. Stable Persistence cleanup preserves the original failure; a failed cleanup does not prove connection reuse is safe; see [Failure Handling](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md#failure-handling). Rolling back, retrying and logging are the Host's job; the fallback failure path requires discarding the uncertain connection and forbids blind retry (F03).

See [example 04](../../examples/04-handle-failures.php).

## Own the transaction

- **Input:** a qualified connection (an exact native non-persistent `PDO` with multi-statements disabled at construction: `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`) and the shared owner, `LanguageCoreMatchedMutations::for($pdo)->owner()`.
- **Public call:** retain the root, `$root = $owner->newTransaction(); $root->run(static function (): void { ... });`. Inside it, call the service built with the root owner's `hostWork` as its optional third constructor argument (`new LanguageManagementService($languages, $settings, static fn(callable $work): mixed => $owner->hostWork($work))`): its pre-reads, creation and upsert run as trusted work and its matched updates run outside `hostWork`, so every management rule still applies. The repositories' own matched updates (`updateName`, `setActive`, the settings row's `updateSortOrder` and the others) can be called directly too, outside any `hostWork`. **`updateLanguageSortOrder` is not part of the matched root:** the service composed with `hostWork` refuses it with `InvalidTransactionConfigurationException` (after its input validation, before any SQL), because the Ordering move writes behind its own savepoint, which trusted work does not allow. Run moves on the ordinary two-argument service, outside the root. This is a different operation from the matched `updateSortOrder` of the settings row. A throw requests the rollback. The root commits once when the callback returns.
- **Result:** the root, not the service, begins and ends the transaction. A creation or matched update made inside it is pending until the root's commit, kept by the confirmed commit; a throw requests the rollback and the exact failure escapes, but only the root's receipt says whether the end was confirmed (`RolledBack` with host action `None`) or the connection must be stopped and reconciled (`StopAndReconcileConnection`, outcome `Unknown` or `Lost`). A throw alone does not tell whether the connection is usable: read the root's `settlement()` (its host action and transaction outcome) on return and on throw before any further SQL on the connection. A matched update does **not** join a raw `beginTransaction()`: it is refused with `InvalidTransactionConfigurationException` before any write and the raw transaction stays yours. Creations and sort-order moves keep joining a raw caller-owned transaction as before (see the Package Reference for their undo semantics).
- **Boundary:** without a surrounding transaction each write is stored as it runs, so a multi-step operation such as `createLanguage` is not atomic on its own. Concurrent creations can read the same next sort position, and sort positions are not guaranteed to be unique or contiguous. Settings initialization writes its position only in INSERT, so a late initializer cannot undo a completed move. There is no later sort-position write: a settings upsert failure in create may leave the preceding identity in autocommit, while rollback of a caller-owned transaction remains the caller's responsibility. Custom settings repository implementers must accept the optional fourth `?int $initialSortOrder = null` parameter and its insert-only semantics; old three-argument calls keep default `0` on insert and preserve position on duplicate (see the Package Reference, Extending).

See [example 05](../../examples/05-caller-owned-transaction.php).
