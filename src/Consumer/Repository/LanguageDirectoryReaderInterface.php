<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Consumer\Repository;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Exception\LanguageStorageException;

/**
 * Consumer API of the language registry: the languages available to consumers (the ACTIVE ones) and the default
 * language chosen among them, without the Host querying `maa_language_core_languages` or
 * `maa_language_core_language_settings` itself. Read-only. `findActiveByCode`, `findActiveById`, `listActive` and
 * `findDefaultActive` return `LanguageDirectoryEntryDTO` (every entry carries the settings row when there is one); `listActiveForSelect`
 * returns a `LanguageCollectionDTO` of `LanguageDTO` (with `direction` and `icon`, without `sortOrder`).
 * Reading a language of any state by id or code belongs to the Management side (`LanguageSearchReaderInterface::getById`
 * and `getByCode`).
 *
 * A lookup that finds nothing returns `null`. An empty code or an id below 1 is an input fast path that returns `null`
 * without a query; this is a read contract on the input, not a physical guarantee that the database cannot hold such
 * a row. Failures are raised, never returned: a thrown native or Host throwable propagates unchanged; a returned false
 * from prepare/query/execute raises `LanguageStorageException` with a diagnostic previous only when usable; a returned
 * false from a required cursor close raises `LanguageStorageException` without an invented previous; an unreadable row
 * raises `LanguageStorageException`. Exact table: the Package Reference, Failure Handling.
 */
interface LanguageDirectoryReaderInterface
{
    /**
     * The ACTIVE language whose code equals the supplied code under the column collation
     * (`utf8mb4_unicode_ci` in the shipped schema, case-insensitive). Returns the stored code
     * with its stored casing; input is not normalized and equality is not substring or wildcard matching.
     * Returns `null` for no match, an inactive match or an empty input code.
     *
     * @throws LanguageStorageException
     */
    public function findActiveByCode(string $code): ?LanguageDirectoryEntryDTO;

    /**
     * The ACTIVE language with that id, the same entry `findActiveByCode` returns for its code (the settings row when
     * there is one). Returns `null` for no match, an inactive match or an id below 1 (without a query).
     *
     * @throws LanguageStorageException
     */
    public function findActiveById(int $id): ?LanguageDirectoryEntryDTO;

    /**
     * Every active language, ordered by id ascending. The registry has no declared maximum, so the whole set is returned, never cut off or refused.
     *
     * @return list<LanguageDirectoryEntryDTO>
     * @throws LanguageStorageException
     */
    public function listActive(): array;

    /**
     * The active language with no fallback that has the lowest id (`ORDER BY id ASC LIMIT 1`). `null` when there is
     * none.
     *
     * @throws LanguageStorageException
     */
    public function findDefaultActive(): ?LanguageDirectoryEntryDTO;

    /**
     * The languages a consumer can choose from: the ACTIVE languages that have a settings row, ordered by `sort_order`
     * then `id`, with the direction and icon of the settings row. An icon stored as an empty string is returned as
     * `null` (as in every `LanguageDTO`). A language without a settings row is left out (unlike
     * `listActive`, which ignores settings and orders by id). An empty collection means there are none. This is a selector over the whole set: it is complete, never paginated and never cut off.
     *
     * @throws LanguageStorageException
     */
    public function listActiveForSelect(): LanguageCollectionDTO;
}
