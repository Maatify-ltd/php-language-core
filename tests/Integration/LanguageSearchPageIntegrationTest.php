<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Repository\LanguageSearchPageReaderInterface;
use Maatify\LanguageCore\Repository\LanguageSearchReaderInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `LanguageSearchPageReaderInterface::searchPage` on a real database with a registry of thousands of languages: the page
 * comes from `maatify/php-persistence` (`PdoPaginator`), the package adds only the SQL shape, the whitelist of sort
 * keys and the mapping to `LanguageDirectoryEntryDTO`. Every expectation is computed by a query written independently
 * of the reader, over the fixture rows only (`ZXP` name prefix, or explicit ids for invalid rows), inside a transaction
 * that is rolled back. Hydration-failure coverage uses buffered connections; it does not claim unbuffered cleanup.
 */
final class LanguageSearchPageIntegrationTest extends MariaDbTestCase
{
    private const BASE_ID = 40000;
    private const FIXTURE = 2500;

    private PdoLanguageSearchReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->beginTransaction();
        $this->seed(self::FIXTURE);
        $this->reader = new PdoLanguageSearchReader($this->pdo);
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        parent::tearDown();
    }

    private static function fixture(): LanguageSearchCriteria
    {
        return new LanguageSearchCriteria(nameContains: 'ZXP ');
    }

    public function test_the_paged_read_is_a_contract_of_its_own_returning_the_persistence_page_result(): void
    {
        $method = new \ReflectionMethod(LanguageSearchPageReaderInterface::class, 'searchPage');

        self::assertInstanceOf(LanguageSearchPageReaderInterface::class, $this->reader);
        self::assertSame(PageResultDTO::class, (string) $method->getReturnType());
        self::assertSame(['searchPage'], array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(LanguageSearchPageReaderInterface::class))->getMethods()));
        self::assertNotContains('searchPage', get_class_methods(LanguageSearchReaderInterface::class), 'the whole-set contract is unchanged: its implementers need no paged read');
        self::assertFalse(class_exists('Maatify\\LanguageCore\\DTO\\LanguagePageDTO'), 'the page type is the persistence one, never a package copy (Package Building Standard §11)');
    }

    public function test_the_default_page_is_twenty_rows_by_sort_order_then_id_with_the_counts_of_a_registry_of_thousands(): void
    {
        $page = $this->reader->searchPage(self::fixture(), new PageRequest());

        self::assertSame(1, $page->page);
        self::assertSame(20, $page->perPage);
        self::assertSame(self::FIXTURE, $page->filtered);
        self::assertSame(IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'), $page->total);
        self::assertSame(125, $page->totalPages);
        self::assertTrue($page->hasNext);
        self::assertFalse($page->hasPrevious);
        self::assertSame('sort_order', $page->sortBy);
        self::assertSame(SortDirectionEnum::Asc, $page->sortDirection);
        self::assertSame($this->expectedIds('s.sort_order ASC, l.id ASC', 0, 20), $this->ids($page));
    }

    public function test_walking_every_page_returns_every_matching_language_exactly_once_in_order(): void
    {
        $seen = [];
        $page = 1;

        do {
            $result = $this->reader->searchPage(self::fixture(), new PageRequest(page: $page, perPage: 200));
            self::assertSame($page, $result->page);
            array_push($seen, ...$this->ids($result));
            $page++;
        } while ($result->hasNext);

        self::assertSame(13, $page - 1);
        self::assertSame($this->expectedIds('s.sort_order ASC, l.id ASC', 0, self::FIXTURE), $seen);
        self::assertCount(self::FIXTURE, array_unique($seen));
    }

    public function test_a_page_size_above_the_persistence_maximum_is_cut_to_it_and_never_widens_the_read(): void
    {
        $page = $this->reader->searchPage(self::fixture(), new PageRequest(perPage: 100000));

        self::assertSame(200, $page->perPage);
        self::assertCount(200, $page->data);
    }

    public function test_each_whitelisted_sort_key_orders_the_page_in_both_directions(): void
    {
        $orders = [
            'id' => 'l.id',
            'code' => 'l.code',
            'name' => 'l.name',
            'sort_order' => 's.sort_order',
            'is_active' => 'l.is_active',
        ];

        foreach ($orders as $key => $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $page = $this->reader->searchPage(self::fixture(), new PageRequest(page: 3, perPage: 50, sortBy: $key, sortDirection: $direction));

                self::assertSame($key, $page->sortBy);
                self::assertSame($direction, $page->sortDirection->value);
                // The paginator ends a sort by another key with `id ASC`; a sort by `id` is that direction alone.
                $order = $key === 'id' ? 'l.id ' . $direction : $column . ' ' . $direction . ', l.id ASC';
                self::assertSame($this->expectedIds($order, 100, 50), $this->ids($page), $key . ' ' . $direction);
            }
        }
    }

    public function test_an_unknown_sort_key_falls_back_to_the_default_and_never_reaches_the_sql(): void
    {
        $page = $this->reader->searchPage(self::fixture(), new PageRequest(sortBy: 'id; DROP TABLE maa_language_core_languages', sortDirection: 'sideways'));

        self::assertSame('sort_order', $page->sortBy);
        self::assertSame(SortDirectionEnum::Asc, $page->sortDirection);
        self::assertSame($this->expectedIds('s.sort_order ASC, l.id ASC', 0, 20), $this->ids($page));
        self::assertSame(self::FIXTURE, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE name LIKE 'ZXP %'"));
    }

    public function test_the_sort_key_and_the_sort_direction_fall_back_independently(): void
    {
        $cases = [
            'unknown key, ASC' => [new PageRequest(sortBy: 'nope', sortDirection: 'ASC'), 's.sort_order ASC, l.id ASC', 'sort_order', SortDirectionEnum::Asc],
            'unknown key, DESC' => [new PageRequest(sortBy: 'nope', sortDirection: 'DESC'), 's.sort_order DESC, l.id ASC', 'sort_order', SortDirectionEnum::Desc],
            'unknown key, unknown direction' => [new PageRequest(sortBy: 'nope', sortDirection: 'sideways'), 's.sort_order ASC, l.id ASC', 'sort_order', SortDirectionEnum::Asc],
            'valid key, unknown direction' => [new PageRequest(sortBy: 'name', sortDirection: 'sideways'), 'l.name ASC, l.id ASC', 'name', SortDirectionEnum::Asc],
            'valid key, no direction' => [new PageRequest(sortBy: 'code'), 'l.code ASC, l.id ASC', 'code', SortDirectionEnum::Asc],
        ];

        foreach ($cases as $label => [$request, $order, $sortBy, $direction]) {
            $page = $this->reader->searchPage(self::fixture(), $request);

            self::assertSame($sortBy, $page->sortBy, $label);
            self::assertSame($direction, $page->sortDirection, $label);
            self::assertSame($this->expectedIds($order, 0, 20), $this->ids($page), $label);
        }
    }

    public function test_the_order_of_the_criteria_does_not_choose_the_page_order_the_request_does(): void
    {
        $byCode = new LanguageSearchCriteria(nameContains: 'ZXP ', order: LanguageSearchOrderEnum::ByCode);

        self::assertSame($this->expectedIds('s.sort_order ASC, l.id ASC', 0, 20), $this->ids($this->reader->searchPage($byCode, new PageRequest())));
        self::assertSame($this->expectedIds('l.code DESC, l.id ASC', 0, 20), $this->ids($this->reader->searchPage($byCode, new PageRequest(sortBy: 'code', sortDirection: 'DESC'))));
    }

    public function test_the_filters_apply_to_the_page_and_to_the_filtered_count_while_the_total_stays_the_registry(): void
    {
        $criteria = new LanguageSearchCriteria(nameContains: 'ZXP ', isActive: false, requireSettings: true);
        $expected = $this->expectedIds('l.id ASC', 0, self::FIXTURE, 'AND l.is_active = 0 AND s.language_id IS NOT NULL');

        $page = $this->reader->searchPage($criteria, new PageRequest(perPage: 200, sortBy: 'id'));

        self::assertSame(count($expected), $page->filtered);
        self::assertSame(IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'), $page->total);
        self::assertSame(array_slice($expected, 0, 200), $this->ids($page));
        self::assertSame($page->filtered, $this->reader->count($criteria), 'the filtered count is the count of the same criteria');
    }

    public function test_a_page_past_the_last_returns_to_the_first_as_the_persistence_paginator_defines_it(): void
    {
        $page = $this->reader->searchPage(self::fixture(), new PageRequest(page: 999999, perPage: 200));

        self::assertSame(1, $page->page);
        self::assertCount(200, $page->data);
        self::assertSame(13, $page->totalPages);
    }

    public function test_no_match_is_an_empty_first_page_with_the_registry_total(): void
    {
        $page = $this->reader->searchPage(new LanguageSearchCriteria(code: 'no-such-code'), new PageRequest(page: 4));

        self::assertSame([], $page->data);
        self::assertSame(1, $page->page);
        self::assertSame(0, $page->filtered);
        self::assertSame(0, $page->totalPages);
        self::assertFalse($page->hasNext);
        self::assertFalse($page->hasPrevious);
        self::assertSame(IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'), $page->total);
    }

    public function test_an_id_list_of_thousands_is_paged_whole(): void
    {
        $ids = [];
        for ($i = 1; $i <= self::FIXTURE; $i++) {
            $ids[] = self::BASE_ID + $i;
        }

        $page = $this->reader->searchPage(new LanguageSearchCriteria(ids: $ids), new PageRequest(page: 2, perPage: 200, sortBy: 'id'));

        self::assertSame(self::FIXTURE, $page->filtered);
        self::assertSame(array_slice($ids, 200, 200), $this->ids($page));
    }

    public function test_an_entry_of_the_page_carries_its_language_and_settings(): void
    {
        $page = $this->reader->searchPage(new LanguageSearchCriteria(ids: [self::BASE_ID + 1]), new PageRequest());
        $entry = $page->data[0];

        self::assertInstanceOf(LanguageDirectoryEntryDTO::class, $entry);
        self::assertSame(self::BASE_ID + 1, $entry->id);
        self::assertSame('ZXP 00001', $entry->name);
        self::assertSame('zxp00001', $entry->code);
        self::assertTrue($entry->hasSettings());
    }

    /** @return array<string, array{string, int}> */
    public static function unreadablePageRows(): array
    {
        $cases = [];
        foreach (['empty name', 'invalid flag', 'empty direction'] as $corruption) {
            foreach (['exception' => PDO::ERRMODE_EXCEPTION, 'silent' => PDO::ERRMODE_SILENT, 'warning' => PDO::ERRMODE_WARNING] as $name => $mode) {
                $cases[$corruption . ' / ' . $name] = [$corruption, $mode];
            }
        }
        return $cases;
    }

    #[DataProvider('unreadablePageRows')]
    public function test_a_selected_unreadable_row_raises_the_mapper_failure_instead_of_a_partial_or_empty_page(string $corruption, int $mode): void
    {
        $this->pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
        self::assertTrue($this->pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY));
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
        $valid = self::BASE_ID + 1;
        $invalid = self::BASE_ID + 2;
        if ($corruption === 'empty name') {
            $this->pdo->exec("UPDATE maa_language_core_languages SET name = '' WHERE id = " . $invalid);
        } elseif ($corruption === 'invalid flag') {
            $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 2 WHERE id = ' . $invalid);
        } else {
            $sqlMode = IntegrationDatabase::scalar($this->pdo, 'SELECT @@SESSION.sql_mode');
            self::assertIsString($sqlMode);
            $this->pdo->exec("SET SESSION sql_mode = ''");
            try {
                $this->pdo->exec("UPDATE maa_language_core_language_settings SET direction = 'sideways' WHERE language_id = " . $invalid);
            } finally {
                $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($sqlMode));
            }
        }

        // Explicit ids avoid a name/active filter accidentally hiding the invalid row. Both have settings.
        $rows = IntegrationDatabase::rows($this->pdo, 'SELECT l.id, l.name, l.is_active, s.direction FROM maa_language_core_languages l INNER JOIN maa_language_core_language_settings s ON s.language_id = l.id WHERE l.id IN (' . $valid . ', ' . $invalid . ') ORDER BY l.id');
        self::assertSame([$valid, $invalid], array_map(static fn(array $row): int => IntegrationDatabase::toInt($row['id']), $rows));
        self::assertSame('ZXP 00001', $rows[0]['name']);
        match ($corruption) {
            'empty name' => self::assertSame('', $rows[1]['name']),
            'invalid flag' => self::assertSame(2, IntegrationDatabase::toInt($rows[1]['is_active'])),
            default => self::assertSame('', $rows[1]['direction']),
        };
        $criteria = new LanguageSearchCriteria(ids: [$valid, $invalid]);
        $first = $this->reader->searchPage($criteria, new PageRequest(perPage: 1, sortBy: 'id'));
        self::assertSame([$valid], $this->ids($first));
        self::assertSame(2, $first->filtered);

        foreach ([new PageRequest(perPage: 2, sortBy: 'id'), new PageRequest(page: 2, perPage: 1, sortBy: 'id')] as $request) {
            try {
                $this->reader->searchPage($criteria, $request);
                self::fail('The selected unreadable row must fail the whole page');
            } catch (LanguageStorageException $failure) {
                self::assertSame(LanguageStorageException::class, $failure::class);
                self::assertSame(LanguageStorageException::unreadableRow('maa_language_core_languages')->getMessage(), $failure->getMessage());
                self::assertNull($failure->getPrevious(), 'mapper failure is not a wrapped paginator or driver failure');
            }
        }
        self::assertSame($mode, $this->pdo->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function test_a_page_entry_without_settings_has_legal_null_fields_and_no_settings(): void
    {
        $this->pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
        $id = self::BASE_ID + 5; // seed deliberately omits every fifth settings row.
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        $page = $this->reader->searchPage(new LanguageSearchCriteria(ids: [$id]), new PageRequest());
        self::assertSame([$id], $this->ids($page));
        self::assertFalse($page->data[0]->hasSettings());
        self::assertSame([null, null, null], [$page->data[0]->direction, $page->data[0]->icon, $page->data[0]->sortOrder]);
    }

    public function test_a_failing_statement_is_the_connections_exception_or_the_paginators_exception_by_error_mode(): void
    {
        foreach ([PDO::ERRMODE_EXCEPTION => \PDOException::class, PDO::ERRMODE_SILENT => PaginationExecutionException::class] as $mode => $expected) {
            $reader = new PdoLanguageSearchReader(IntegrationDatabase::informationSchema($mode));

            try {
                $reader->searchPage(self::fixture(), new PageRequest());
                self::fail('searchPage must fail on a database without the tables (mode ' . $mode . ')');
            } catch (\Throwable $e) {
                self::assertInstanceOf($expected, $e, 'mode ' . $mode);

                if ($mode === PDO::ERRMODE_EXCEPTION) {
                    self::assertSame(\PDOException::class, $e::class, 'the connection\'s own exception, unchanged');
                    self::assertNull($e->getPrevious());
                } else {
                    // PaginationExecutionException propagates directly; no LanguageStorageException wrapper.
                    self::assertInstanceOf(PaginationExecutionException::class, $e, 'the paginator\'s exception propagates directly');
                    self::assertNull($e->getPrevious(), 'no driver error is invented');
                }
            }
        }
    }

    /**
     * @param PageResultDTO<LanguageDirectoryEntryDTO> $page
     * @return list<int>
     */
    private function ids(PageResultDTO $page): array
    {
        $ids = [];
        foreach ($page->data as $entry) {
            $ids[] = $entry->id;
        }

        return $ids;
    }

    /**
     * The expected ids written independently of the reader: the fixture rows ordered by `$order`, sliced.
     *
     * @return list<int>
     */
    private function expectedIds(string $order, int $offset, int $length, string $extra = ''): array
    {
        $rows = $this->pdo->query(
            "SELECT l.id FROM maa_language_core_languages l LEFT JOIN maa_language_core_language_settings s ON s.language_id = l.id
             WHERE l.name LIKE 'ZXP %' $extra ORDER BY $order",
        );
        self::assertNotFalse($rows);

        $ids = [];
        foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = IntegrationDatabase::toInt($id);
        }

        return array_slice($ids, $offset, $length);
    }

    private function seed(int $count): void
    {
        $languages = $this->pdo->prepare('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (?, ?, ?, ?)');
        $settings = $this->pdo->prepare('INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order) VALUES (?, ?, ?, ?)');

        for ($i = 1; $i <= $count; $i++) {
            $id = self::BASE_ID + $i;
            $languages->execute([$id, sprintf('ZXP %05d', $i), sprintf('zxp%05d', $i), $i % 3 === 0 ? 0 : 1]);

            if ($i % 5 !== 0) {
                $settings->execute([$id, $i % 2 === 0 ? 'rtl' : 'ltr', null, $i % 13 + 1]);
            }
        }
    }
}
