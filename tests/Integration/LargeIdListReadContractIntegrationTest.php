<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Repository\Pdo\LanguageDirectorySql;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/** Public whole-set/count/page reads agree for large inputs on native/emulated connections, without duplicate rows. */
final class LargeIdListReadContractIntegrationTest extends MariaDbTestCase
{
    /** @return array<string, array{bool, int}> */
    public static function modes(): array
    {
        $cases = [];
        foreach ([false, true] as $emulated) {
            foreach (LanguageCoreErrorModeIntegrationTest::allErrorModes() as $name => [$mode]) {
                $cases[($emulated ? 'emulated ' : 'native ') . $name] = [$emulated, $mode];
            }
        }
        return $cases;
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([['Alpha', 'aa', true], ['Alpha', 'ab', true], ['Beta', 'ac', true], ['Alpha', 'ad', false], ['Alpha', 'ae', true]] as [$name, $code, $active]) {
            $id = $this->addLanguage($name, $code, $active);
            if ($id <= 4) {
                $this->addSettings($id, 'rtl', sortOrder: $id === 3 ? 2 : 7);
            }
        }
    }

    #[DataProvider('modes')]
    public function test_large_repeated_ids_keep_counts_filters_order_pages_and_connection_state(bool $emulated, int $mode): void
    {
        $pdo = IntegrationDatabase::another($mode);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        self::assertSame($emulated, $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        $reader = new PdoLanguageSearchReader($pdo);
        $ids = array_merge([1, 2, 3, 4, 5, PHP_INT_MAX], array_fill(0, 65536, 2));
        if (PHP_INT_SIZE === 8) {
            $ids[] = (int) '4294967296';
        }
        $criteria = new LanguageSearchCriteria(ids: $ids, order: LanguageSearchOrderEnum::BySortOrderThenId);
        self::assertSame([3, 1, 2, 4, 5], self::ids($reader->search($criteria)));
        self::assertSame(5, $reader->count($criteria));
        $page = $reader->searchPage($criteria, new PageRequest(page: 2, perPage: 2));
        self::assertSame([1, 2], self::ids($page->data), 'offset and id tie-break are preserved');
        self::assertSame([5, 5, 2, 2, 3, true, true], [$page->total, $page->filtered, $page->page, $page->perPage, $page->totalPages, $page->hasNext, $page->hasPrevious]);
        self::assertSame(['sort_order', SortDirectionEnum::ASC], [$page->sortBy, $page->sortDirection]);
        $allFilters = new LanguageSearchCriteria(ids: $ids, code: 'AB', codeContains: 'a', nameContains: 'Alpha', text: 'Alpha', isActive: true, direction: TextDirectionEnum::Rtl, requireSettings: true);
        self::assertSame([2], self::ids($reader->search($allFilters)));
        self::assertSame(1, $reader->count($allFilters));
        $filtered = $reader->searchPage($allFilters, new PageRequest(perPage: 2));
        self::assertSame([5, 1], [$filtered->total, $filtered->filtered]);
        self::assertSame([2], self::ids($filtered->data));
        $none = new LanguageSearchCriteria(ids: array_fill(0, 65536, PHP_INT_MAX));
        self::assertSame([], $reader->search($none));
        self::assertSame(0, $reader->count($none));
        $empty = $reader->searchPage($none, new PageRequest(page: 9, perPage: 2));
        self::assertSame([[], 5, 0, 1, 0, false, false], [$empty->data, $empty->total, $empty->filtered, $empty->page, $empty->totalPages, $empty->hasNext, $empty->hasPrevious]);
        self::assertSame([1, 2, 3, 4, 5], self::ids($reader->search(new LanguageSearchCriteria())));
        self::assertSame([2, 3], self::ids($reader->search(new LanguageSearchCriteria(ids: [2, 2, 3]))));
        self::assertSame($ids, $criteria->ids, 'criteria retain their input order, duplicates and integer boundaries');
        self::assertSame($emulated, $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        self::assertSame($mode, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        self::assertFalse($pdo->inTransaction());
    }

    #[DataProvider('modes')]
    public function test_a_selected_unreadable_row_still_fails_search_and_page(bool $emulated, int $mode): void
    {
        $this->pdo->exec("UPDATE maa_language_core_languages SET name = '' WHERE id = 2");
        $pdo = IntegrationDatabase::another($mode);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        $reader = new PdoLanguageSearchReader($pdo);
        $criteria = new LanguageSearchCriteria(ids: array_fill(0, 65536, 2));
        self::assertSame(1, $reader->count($criteria));
        foreach ([fn() => $reader->search($criteria), fn() => $reader->searchPage($criteria, new PageRequest())] as $read) {
            try {
                $read();
                self::fail('A large list must not hide an unreadable selected row (F08)');
            } catch (LanguageStorageException $failure) {
                self::assertSame(LanguageStorageException::unreadableRow('maa_language_core_languages')->getMessage(), $failure->getMessage());
            }
        }
    }

    public function test_the_large_predicate_has_a_real_query_plan_and_measured_public_read(): void
    {
        $this->expectOutputRegex('/F14 plan=\\[.+\\]; public page elapsed=[0-9.]+ms/');
        $pdo = IntegrationDatabase::another();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $criteria = new LanguageSearchCriteria(ids: range(1, 65536));
        [$where, $parameters] = LanguageDirectorySql::where($criteria);
        $statement = $pdo->prepare('EXPLAIN ' . LanguageDirectorySql::SELECT . ' ' . $where . ' ORDER BY s.sort_order ASC, l.id ASC LIMIT 2');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        self::assertTrue($statement->execute($parameters));
        $plan = $statement->fetchAll(PDO::FETCH_ASSOC);
        self::assertNotEmpty($plan);
        $start = hrtime(true);
        $page = (new PdoLanguageSearchReader($pdo))->searchPage($criteria, new PageRequest(perPage: 2));
        $milliseconds = (hrtime(true) - $start) / 1_000_000;
        self::assertSame([5, 5], [$page->total, $page->filtered]);
        self::assertSame([5, 3], self::ids($page->data));
        printf("\nF14 plan=%s; public page elapsed=%.3fms (five stored rows, 65536 input ids; observation, no SLO).\n", json_encode($plan, JSON_THROW_ON_ERROR), $milliseconds);
    }

    #[DataProvider('modes')]
    public function test_php_ids_above_unsigned_int_never_clip_to_a_stored_boundary(bool $emulated, int $mode): void
    {
        if (PHP_INT_SIZE === 4) {
            self::assertSame(2147483647, PHP_INT_MAX);
            return;
        }
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (4294967295, 'Boundary', 'max', 1)");
        $pdo = IntegrationDatabase::another($mode);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        $reader = new PdoLanguageSearchReader($pdo);
        $outside = array_merge([(int) '4294967296', PHP_INT_MAX], array_fill(0, 65536, PHP_INT_MAX));
        $criteria = new LanguageSearchCriteria(ids: $outside);
        self::assertSame([], $reader->search($criteria));
        self::assertSame(0, $reader->count($criteria));
        $page = $reader->searchPage($criteria, new PageRequest());
        self::assertSame([6, 0, []], [$page->total, $page->filtered, $page->data]);
        $boundary = new LanguageSearchCriteria(ids: array_fill(0, 65536, (int) '4294967295'));
        self::assertSame([(int) '4294967295'], self::ids($reader->search($boundary)));
    }

    /**
     * @param list<LanguageDirectoryEntryDTO> $entries
     * @return list<int>
     */
    private static function ids(array $entries): array
    {
        return array_map(static fn(LanguageDirectoryEntryDTO $entry): int => $entry->id, $entries);
    }
}
