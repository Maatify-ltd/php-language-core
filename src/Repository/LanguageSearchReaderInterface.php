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
     * The language with that id, active or not, or `null` when no language has it. An id below 1 is an input fast
     * path that returns `null` without a query; this is a read contract, not proof that a row with such an id cannot
     * exist in the database. An active language without a settings row is returned with `hasSettings()` false. The
     * lookup predicates are distinct from those of `search`.
     *
     * @throws LanguageStorageException
     */
    public function getById(int $id): ?LanguageDirectoryEntryDTO;

    /**
     * The language whose code equals the supplied code under the column collation (`utf8mb4_unicode_ci` in the shipped
     * schema, case-insensitive), active or not: the same entry `getById` returns for its id, with the stored code and
     * casing. Equality, not substring or wildcard matching; the input is not trimmed or normalized. `null` when no
     * language matches. An empty code is an input fast path that returns `null` without a query; this is a read
     * contract, not proof that a row with an empty code cannot exist in the database. No package-imposed cap on the
     * result count; server packet and resource limits still apply.
     *
     * @throws LanguageStorageException
     */
    public function getByCode(string $code): ?LanguageDirectoryEntryDTO;

    /**
     * How many languages match the criteria. The result ignores any ordering set on the criteria.
     *
     * @throws LanguageStorageException
     */
    public function count(LanguageSearchCriteria $criteria): int;
}
