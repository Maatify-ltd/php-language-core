<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Exception\LanguageStorageException;

/**
 * Operational Read contract for filtering the language registry: the language-side filters and orders a Host list
 * needs (ids, code, codes, name, free text, active flag, direction, with or without settings), so that the Host never joins its
 * own tables with the Package tables. A Host combines the result with its own rows in memory.
 *
 * The registry has no declared maximum: `search` returns every match, never cut off or refused, and `count`
 * is only a number. A page of the same filters is read with
 * `LanguageSearchPageReaderInterface::searchPage`. Failures are raised, never returned (see
 * `Consumer\Repository\LanguageDirectoryReaderInterface`).
 */
interface LanguageSearchReaderInterface
{
    /**
     * The languages that match, in the order of the criteria.
     *
     * @return list<LanguageDirectoryEntryDTO>
     * @throws LanguageStorageException
     */
    public function search(LanguageSearchCriteria $criteria): array;

    /**
     * The language with that id, active or not, or `null` when no language has it; an id below 1 cannot exist, so it
     * finds nothing without a query. An active language without a settings row is returned with `hasSettings()` false.
     *
     * @throws LanguageStorageException
     */
    public function getById(int $id): ?LanguageDirectoryEntryDTO;

    /**
     * The language whose code equals the supplied code under the column collation (`utf8mb4_unicode_ci` in the shipped
     * schema, case-insensitive), active or not: the same entry `getById` returns for its id, with the stored code and
     * casing. Equality, not substring or wildcard matching; the input is not trimmed or normalized. `null` when no
     * language matches; an empty code cannot exist, so it finds nothing without a query.
     *
     * @throws LanguageStorageException
     */
    public function getByCode(string $code): ?LanguageDirectoryEntryDTO;

    /**
     * How many languages match.
     *
     * @throws LanguageStorageException
     */
    public function count(LanguageSearchCriteria $criteria): int;
}
