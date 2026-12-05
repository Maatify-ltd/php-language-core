<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Exception\LanguageStorageException;

/**
 * Operational Read contract for filtering the language registry: the language-side filters and orders a Host list
 * needs (id, code, name, free text, active flag, direction, with or without settings), so that the Host never joins its
 * own tables with the Package tables. A Host combines the result with its own rows in memory.
 *
 * The registry has no declared maximum (DEC-009): `search` returns every match, never cut off or refused, and `count`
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
     * How many languages match.
     *
     * @throws LanguageStorageException
     */
    public function count(LanguageSearchCriteria $criteria): int;
}
