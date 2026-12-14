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
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use PDO;

/**
 * PDO implementation of `LanguageSearchReaderInterface` and `LanguageSearchPageReaderInterface`. The filters and orders are SQL, so the collation of the
 * columns decides what a fragment matches; `search` returns every match (the registry has no declared maximum)
 * and `searchPage` pages the same filters through `maatify/php-persistence`'s `PdoPaginator`.
 */
final readonly class PdoLanguageSearchReader implements LanguageSearchReaderInterface, LanguageSearchPageReaderInterface
{
    /**
     * @param PDO $pdo the Host's connection, used as given: this class opens no transaction of its own. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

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
     * @return PageResultDTO<LanguageDirectoryEntryDTO>
     */
    public function searchPage(LanguageSearchCriteria $criteria, PageRequest $request): PageResultDTO
    {
        [$where, $parameters] = LanguageDirectorySql::where($criteria);

        try {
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
        } catch (PaginationExecutionException $failure) {
            // Convert the paginator's PaginationExecutionException, retaining it as
            // the cause. A mapper's original LanguageStorageException is not caught or rewrapped here;
            // other throwable types, including PDOException, are not caught here either.
            throw LanguageStorageException::statementFailed('searchPage', $failure);
        }
    }

    public function getById(int $id): ?LanguageDirectoryEntryDTO
    {
        if ($id < 1) {
            return null;
        }

        return $this->entryBy('id', $id);
    }

    public function getByCode(string $code): ?LanguageDirectoryEntryDTO
    {
        if ($code === '') {
            return null;
        }

        return $this->entryBy('code', $code);
    }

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
