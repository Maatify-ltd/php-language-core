<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\LanguageSearchPageReaderInterface;
use Maatify\LanguageCore\Repository\LanguageSearchReaderInterface;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use PDO;

/**
 * PDO implementation of `LanguageSearchReaderInterface` and `LanguageSearchPageReaderInterface`. Filters and orders
 * are SQL; column collation decides what a fragment matches. `search` returns every match with no cap imposed by this
 * package; `searchPage` pages the same filters through `maatify/php-persistence`'s `PdoPaginator`. This reader does
 * not consult the matched-mutation retirement fence; the Host owns the connection. See the interfaces for result and
 * failure contracts.
 */
final readonly class PdoLanguageSearchReader implements LanguageSearchReaderInterface, LanguageSearchPageReaderInterface
{
    /**
     * @param PDO $pdo the Host's connection, used as given: this class opens no transaction of its own. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

    /** Applies all criteria filters and ordering; returns every match without a declared cap. */
    public function search(LanguageSearchCriteria $criteria): array
    {
        [$where, $parameters] = LanguageDirectorySql::where($criteria);

        $statement = PdoStatements::prepare(
            $this->pdo,
            sprintf(
                '%s %s %s',
                LanguageDirectorySql::SELECT,
                $where,
                LanguageDirectorySql::orderBy($criteria->order),
            ),
        );
        PdoStatements::execute($statement, $parameters);

        return array_map(LanguageRowMapper::directoryEntry(...), PdoStatements::allRows($statement));
    }

    /**
     * Pages the same filters as `search` through `PdoPaginator`; the page request controls ordering. No snapshot
     * guaranteed. Actual shared/native/Host/mapper failures: see `LanguageSearchPageReaderInterface`.
     *
     * @return PageResultDTO<LanguageDirectoryEntryDTO>
     */
    public function searchPage(LanguageSearchCriteria $criteria, PageRequest $request): PageResultDTO
    {
        [$where, $parameters] = LanguageDirectorySql::where($criteria);

        return (new PdoPaginator())->paginate(
            $this->pdo,
            new PdoPaginationQueryDescriptor(
                LanguageDirectorySql::COUNT_ALL,
                [],
                LanguageDirectorySql::COUNT . ' ' . $where,
                $parameters,
                LanguageDirectorySql::SELECT . ' ' . $where,
                $parameters,
            ),
            $request,
            LanguageDirectorySql::paginationConfig(),
            LanguageRowMapper::directoryEntry(...),
        );
    }

    /** Any state, optional settings (LEFT JOIN); `null` on no match. `id` below 1 is an input fast path (no query). */
    public function getById(int $id): ?LanguageDirectoryEntryDTO
    {
        if ($id < 1) {
            return null;
        }

        return $this->entryBy('id', $id);
    }

    /** Any state, optional settings (LEFT JOIN); `null` on no match or empty input (fast path, no query). Code equality under column collation. */
    public function getByCode(string $code): ?LanguageDirectoryEntryDTO
    {
        if ($code === '') {
            return null;
        }

        return $this->entryBy('code', $code);
    }

    /** Applies the criteria's filters; ordering on the criteria is ignored. Throws {@see LanguageStorageException} when the count row is unreadable. */
    public function count(LanguageSearchCriteria $criteria): int
    {
        [$where, $parameters] = LanguageDirectorySql::where($criteria);

        $statement = PdoStatements::prepare($this->pdo, LanguageDirectorySql::COUNT . ' ' . $where);
        PdoStatements::execute($statement, $parameters);

        $row = PdoStatements::fetchRow($statement);

        if ($row === null) {
            throw LanguageStorageException::unreadableRow('maa_language_core_languages');
        }

        return PdoStatements::integer($row['n'] ?? null, 'maa_language_core_languages', 0);
    }

    /**
     * The entry of any state whose identity column equals the bound value: one statement.
     *
     * @param 'id'|'code' $column a fixed identity column chosen by the caller, never input
     */
    private function entryBy(string $column, int|string $value): ?LanguageDirectoryEntryDTO
    {
        $statement = PdoStatements::prepare($this->pdo, LanguageDirectorySql::SELECT . ' WHERE l.' . $column . ' = :' . $column . ' LIMIT 1');
        PdoStatements::execute($statement, [$column => $value]);

        $row = PdoStatements::fetchRow($statement);

        return $row === null ? null : LanguageRowMapper::directoryEntry($row);
    }
}
