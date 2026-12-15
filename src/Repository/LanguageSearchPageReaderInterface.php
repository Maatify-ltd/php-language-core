<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;

/**
 * The paged read of the language registry, for a list that must not load the whole match (private integration record).
 * It is a contract of its own, apart from `LanguageSearchReaderInterface`, so the consumers of the whole-set reads
 * (`search`, `count`, `getById`, `getByCode`) neither depend on `maatify/php-persistence`'s page types nor have to implement a read
 * they do not use. The registry has no declared maximum; a page limit is not a registry limit.
 */
interface LanguageSearchPageReaderInterface
{
    /**
     * One page of the languages that match `$criteria`, read by `maatify/php-persistence`'s `PdoPaginator`, which also
     * owns the normalization of the request: a page below 1 or unreadable is the first page, a page above the last
     * returns to the first, and the page size is cut to the paginator's configured bounds (default 20, at most 200).
     * Note that the sort key and the sort direction fall back independently: a key outside the whitelist is
     * `sort_order`, and a direction that is not ASC or DESC (any case) is ascending, so an unknown key with DESC is
     * `sort_order` descending.
     *
     * The sort keys are `id`, `code`, `name`, `sort_order` and `is_active`; the default is `sort_order` ascending. A
     * sort by any other key ends with `id` ascending as its tie-breaker, so the order is deterministic for an
     * unchanged data set (rows written between two page reads can move between pages: the counts and the page are
     * separate reads, not one snapshot); a sort by `id` follows the chosen direction alone (the paginator adds no
     * second `id` term). Unlike `LanguageSearchReaderInterface::search`, the order is chosen by the request, and
     * `LanguageSearchCriteria::$order` is ignored here.
     *
     * When sorted by `sort_order`, a language without a settings row sorts as the database sorts NULL: first ascending, last descending.
     * `total` is every language in the registry and `filtered` the languages that match the criteria; the two counts
     * and the page are separate reads (see `PageResultDTO`).
     *
     * The package guarantees no snapshot. A consumer that needs one reads the pages inside a transaction at a suitable isolation level on its own connection
     * (the package uses the connection as given).
     *
     * Failures follow the package's error modes: on a connection in `PDO::ERRMODE_EXCEPTION` the `PDOException` is the
     * connection's own, unchanged; on a connection that does not throw, a failed statement propagates the paginator's
     * `PaginationExecutionException` directly (no package wrapper; in `ERRMODE_WARNING` an exception that a Host error
     * handler throws for the `E_WARNING` replaces it). The paginator does not expose its statement's driver error, so
     * unlike the other reads there is no driver `PDOException` to keep, and none is invented.
     *
     * @return PageResultDTO<LanguageDirectoryEntryDTO>
     * @throws \Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException
     * @throws \Maatify\LanguageCore\Exception\LanguageStorageException when a row cannot be read as a language (no previous exception)
     */
    public function searchPage(LanguageSearchCriteria $criteria, PageRequest $request): PageResultDTO;
}
