<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\LanguageSearchReaderInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * `LanguageSearchReaderInterface` on a real database. Fixtures are a small registry inside a transaction that is
 * rolled back; every other existing language is excluded from the assertions with the `ids` filter or, where the
 * whole registry is read, by comparing with the same query written independently.
 */
final class LanguageSearchReaderIntegrationTest extends MariaDbTestCase
{
    private const A = 9601; // Arabic, rtl, sort 3, active
    private const B = 9602; // English, ltr, sort 1, active, fallback A
    private const C = 9603; // French, ltr, sort 2, inactive
    private const D = 9604; // Bare, no settings, active

    private PdoLanguageSearchReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->beginTransaction();
        $this->language(self::A, 'ZX Arabic', 'zxar', true, null);
        $this->language(self::B, 'ZX English', 'zxen', true, self::A);
        $this->language(self::C, 'ZX French', 'zxfr', false, null);
        $this->language(self::D, 'ZX Bare_100%', 'zxbr', true, null);
        $this->settings(self::A, 'rtl', '/i/ar.svg', 3);
        $this->settings(self::B, 'ltr', null, 1);
        $this->settings(self::C, 'ltr', null, 2);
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

    public function test_the_reader_is_the_contract_with_exactly_search_count_get_by_id_and_get_by_code_and_no_pagination(): void
    {
        self::assertInstanceOf(LanguageSearchReaderInterface::class, $this->reader);
        $methods = array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(LanguageSearchReaderInterface::class))->getMethods());
        sort($methods);
        self::assertSame(['count', 'getByCode', 'getById', 'search'], $methods, 'the whole-set reads and the two single-language lookups; the paged read is its own contract');
        self::assertNotContains('page', get_class_methods($this->reader));
        self::assertFalse(class_exists('Maatify\\LanguageCore\\DTO\\LanguageDirectoryPageDTO'));
    }

    public function test_no_filter_returns_the_whole_registry_ordered_by_id(): void
    {
        $registry = IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages');

        $all = $this->reader->search(new LanguageSearchCriteria());

        self::assertCount($registry, $all);
        $ids = array_map(static fn($e) => $e->id, $all);
        $sorted = $ids;
        sort($sorted);
        self::assertSame($sorted, $ids);
        self::assertSame($registry, $this->reader->count(new LanguageSearchCriteria()));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<int>}> */
    public static function filters(): array
    {
        return [
            'by ids' => [['ids' => [self::C, self::A]], [self::A, self::C]],
            'exact code' => [['code' => 'zxen'], [self::B]],
            'code fragment' => [['codeContains' => 'zxa'], [self::A]],
            'name fragment' => [['nameContains' => 'ZX Fren'], [self::C]],
            'a percent sign is a literal character, not a wildcard' => [['nameContains' => '100%'], [self::D]],
            'a lone percent sign matches only a name that contains it' => [['nameContains' => '%'], [self::D]],
            'an underscore is a literal character, not a wildcard' => [['nameContains' => 'Bare_'], [self::D]],
            'free text matches the name' => [['text' => 'ZX English'], [self::B]],
            'free text matches the code' => [['text' => 'zxfr'], [self::C]],
            'active only' => [['ids' => [self::A, self::B, self::C, self::D], 'isActive' => true], [self::A, self::B, self::D]],
            'inactive only' => [['ids' => [self::A, self::B, self::C, self::D], 'isActive' => false], [self::C]],
            'direction' => [['ids' => [self::A, self::B, self::C, self::D], 'direction' => TextDirectionEnum::Rtl], [self::A]],
            'settings required' => [['ids' => [self::A, self::B, self::C, self::D], 'requireSettings' => true], [self::A, self::B, self::C]],
            'filters are combined with AND' => [['ids' => [self::A, self::B, self::C, self::D], 'isActive' => true, 'direction' => TextDirectionEnum::Ltr, 'requireSettings' => true], [self::B]],
            'nothing matches' => [['code' => 'zx-none'], []],
            'codes alone, in any order and case, no duplicate rows' => [['codes' => ['ZXFR', 'zxar', 'zxar', 'zx-none']], [self::A, self::C]],
            'codes AND ids' => [['ids' => [self::A, self::B], 'codes' => ['zxar', 'zxfr']], [self::A]],
            'codes AND the scalar code' => [['code' => 'zxen', 'codes' => ['zxar', 'zxen']], [self::B]],
            'codes AND a disjoint scalar code' => [['code' => 'zxfr', 'codes' => ['zxar', 'zxen']], []],
            'codes AND active and settings' => [['codes' => ['zxar', 'zxfr', 'zxbr'], 'isActive' => true, 'requireSettings' => true], [self::A]],
            'codes AND text and direction' => [['codes' => ['zxar', 'zxen'], 'text' => 'ZX', 'direction' => TextDirectionEnum::Ltr], [self::B]],
            'codes are equality, not a fragment or wildcard' => [['codes' => ['zx', 'zx%', 'zxa_', '%']], []],
            'an empty codes list omits the filter' => [['ids' => [self::A, self::D], 'codes' => []], [self::A, self::D]],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<int>            $expectedIds
     */
    #[DataProvider('filters')]
    public function test_each_filter_selects_the_documented_languages(array $arguments, array $expectedIds): void
    {
        $criteria = (new \ReflectionClass(LanguageSearchCriteria::class))->newInstanceArgs($arguments);

        self::assertSame($expectedIds, array_map(static fn($e) => $e->id, $this->reader->search($criteria)));
        self::assertSame(count($expectedIds), $this->reader->count($criteria));
    }

    public function test_code_equality_is_shared_by_search_count_and_page_without_rewriting_stored_codes(): void
    {
        $this->language(self::D + 30, 'ZX Regional', 'zx-GB', true, null);
        $this->language(self::D + 31, 'ZX Off', 'zx-Off', false, null);
        foreach ([
            ['ZX-gb', [self::D + 30], ['zx-GB']],
            ['ZX-off', [], []],
            ['ZX', [], []],
            ['ZX-%', [], []],
        ] as [$code, $ids, $codes]) {
            $criteria = new LanguageSearchCriteria(code: $code, isActive: true);
            $entries = $this->reader->search($criteria);
            $page = $this->reader->searchPage($criteria, new PageRequest());

            self::assertSame($ids, array_map(static fn($entry) => $entry->id, $entries));
            self::assertSame($codes, array_map(static fn($entry) => $entry->code, $entries));
            self::assertSame(count($ids), $this->reader->count($criteria));
            self::assertSame(count($ids), $page->filtered);
            self::assertSame($ids, array_map(static fn($entry) => $entry->id, $page->data));
            self::assertSame($codes, array_map(static fn($entry) => $entry->code, $page->data));
        }
    }

    public function test_a_codes_list_keeps_stored_spelling_order_count_and_page_and_compares_literal_text(): void
    {
        $this->language(self::D + 40, 'ZX Numeric', '123', true, null);
        $this->language(self::D + 41, 'ZX Regional', 'zx-GB', true, null);
        $this->language(self::D + 42, 'ZX Accented', 'zxé', true, null);
        $ours = [self::A, self::B, self::C, self::D, self::D + 40, self::D + 41, self::D + 42];
        foreach ([
            [['123'], [self::D + 40]],
            [['0123', '123.0', '1e2', '123 0'], []],
            [['ZX-gb', 'zx-gb', 'ZX-GB'], [self::D + 41]],
            [['ZXE', 'zx-GB-x'], [self::D + 42]],
            [[str_repeat('zxar', 10)], []],
        ] as [$codes, $expected]) {
            $criteria = new LanguageSearchCriteria(ids: $ours, codes: $codes, order: LanguageSearchOrderEnum::ByCode);
            $entries = $this->reader->search($criteria);
            self::assertSame($expected, array_map(static fn($entry) => $entry->id, $entries), json_encode($codes, JSON_THROW_ON_ERROR));
            self::assertSame(count($expected), $this->reader->count($criteria));
            foreach ($entries as $entry) {
                self::assertSame($this->reader->getById($entry->id)?->code, $entry->code, 'the stored spelling is returned');
            }
        }

        $criteria = new LanguageSearchCriteria(codes: ['zxen', 'ZXAR', 'zxfr', 'zxbr', 'zxar'], order: LanguageSearchOrderEnum::BySortOrderThenId);
        self::assertSame([self::B, self::C, self::A, self::D], array_map(static fn($entry) => $entry->id, $this->reader->search($criteria)), 'the criteria order, not the list order');
        $page = $this->reader->searchPage($criteria, new PageRequest(page: 2, perPage: 2, sortBy: 'code', sortDirection: 'ASC'));
        self::assertSame([4, 2, 2], [$page->filtered, $page->page, $page->totalPages]);
        self::assertSame(['zxen', 'zxfr'], array_map(static fn($entry) => $entry->code, $page->data));
    }

    public function test_get_by_code_is_the_same_entry_as_get_by_id_in_any_state(): void
    {
        $this->settings(self::D + 0, 'rtl', '', 9);
        foreach ([[self::A, 'ZXAR'], [self::B, 'zxen'], [self::C, 'zxFR'], [self::D, 'zxbr']] as [$id, $code]) {
            $byCode = $this->reader->getByCode($code);
            self::assertNotNull($byCode);
            self::assertEquals($this->reader->getById($id), $byCode);
            self::assertSame($this->reader->getById($id)?->jsonSerialize(), $byCode->jsonSerialize());
        }
        self::assertFalse($this->reader->getByCode('zxfr')?->isActive, 'an inactive language is found');
        self::assertSame([null, true], [$this->reader->getByCode('zxbr')?->icon, $this->reader->getByCode('zxbr')?->hasSettings()], 'an empty icon is normalized as by getById');
        self::assertSame('zxar', $this->reader->getByCode('ZXAR')?->code, 'the stored spelling');
        self::assertNull($this->reader->getByCode('zx-none'));
        self::assertNull($this->reader->getByCode('zx%'));
        self::assertNull($this->reader->getByCode(''));
    }

    public function test_the_text_filter_is_name_or_code_and_the_fragment_filters_are_independent(): void
    {
        $criteria = new LanguageSearchCriteria(ids: [self::A, self::B, self::C, self::D], text: 'zx', nameContains: 'ZX French');

        self::assertSame([self::C], array_map(static fn($e) => $e->id, $this->reader->search($criteria)));
    }

    /** @return array<string, array{0: LanguageSearchOrderEnum, 1: list<int>}> */
    public static function orders(): array
    {
        return [
            'by id' => [LanguageSearchOrderEnum::ById, [self::A, self::B, self::C, self::D]],
            'by code' => [LanguageSearchOrderEnum::ByCode, [self::A, self::D, self::B, self::C]],
            'by sort order then id, languages without settings last' => [LanguageSearchOrderEnum::BySortOrderThenId, [self::B, self::C, self::A, self::D]],
            'by sort order then name, languages without settings last' => [LanguageSearchOrderEnum::BySortOrderThenName, [self::B, self::C, self::A, self::D]],
        ];
    }

    /** @param list<int> $expectedIds */
    #[DataProvider('orders')]
    public function test_each_order_is_applied_with_an_id_tiebreak(LanguageSearchOrderEnum $order, array $expectedIds): void
    {
        $criteria = new LanguageSearchCriteria(ids: [self::D, self::C, self::B, self::A], order: $order);

        self::assertSame($expectedIds, array_map(static fn($e) => $e->id, $this->reader->search($criteria)));
    }

    public function test_sort_order_ties_are_broken_by_the_selected_second_key(): void
    {
        $this->language(self::D + 1, 'ZX Aardvark', 'zxaa', true, null);
        $this->language(self::D + 2, 'ZX Zebra', 'zxzz', true, null);
        $this->settings(self::D + 1, 'ltr', null, 9);
        $this->settings(self::D + 2, 'ltr', null, 9);
        $ids = [self::D + 2, self::D + 1];

        self::assertSame([self::D + 1, self::D + 2], array_map(static fn($e) => $e->id, $this->reader->search(new LanguageSearchCriteria(ids: $ids, order: LanguageSearchOrderEnum::BySortOrderThenId))));
        $this->pdo->exec('UPDATE maa_language_core_languages SET name = \'ZX Zz\' WHERE id = ' . (self::D + 1));
        $this->pdo->exec('UPDATE maa_language_core_languages SET name = \'ZX Aa\' WHERE id = ' . (self::D + 2));
        self::assertSame([self::D + 2, self::D + 1], array_map(static fn($e) => $e->id, $this->reader->search(new LanguageSearchCriteria(ids: $ids, order: LanguageSearchOrderEnum::BySortOrderThenName))));
    }

    public function test_an_entry_carries_the_settings_and_the_sort_position(): void
    {
        $entry = $this->reader->search(new LanguageSearchCriteria(code: 'zxar'))[0];

        self::assertSame('/i/ar.svg', $entry->icon);
        self::assertSame('rtl', $entry->direction);
        self::assertSame(3, $entry->sortOrder);
        self::assertNull($entry->fallbackLanguageId);
        self::assertSame(self::A, $this->reader->search(new LanguageSearchCriteria(code: 'zxen'))[0]->fallbackLanguageId);
    }

    public function test_a_result_larger_than_the_old_maximum_is_returned_whole(): void
    {
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 0');
        for ($i = 1; $i <= 101; $i++) {
            $this->language(self::D + 100 + $i, 'ZX Bulk ' . $i, 'zxk' . $i, true, null);
        }

        self::assertSame(101, $this->reader->count(new LanguageSearchCriteria(isActive: true)));
        self::assertCount(101, $this->reader->search(new LanguageSearchCriteria(isActive: true)), 'the registry has no declared maximum');
    }

    public function test_a_search_by_thousands_of_ids_returns_every_matching_language(): void
    {
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 0');
        $ids = [];
        for ($i = 1; $i <= 2500; $i++) {
            $ids[] = self::D + 1000 + $i;
            $this->language(self::D + 1000 + $i, 'ZX Many ' . $i, 'zxm' . $i, true, null);
        }

        self::assertCount(2500, $this->reader->search(new LanguageSearchCriteria(isActive: true)));
        self::assertSame(2500, $this->reader->count(new LanguageSearchCriteria(ids: $ids)));
        self::assertCount(2500, $this->reader->search(new LanguageSearchCriteria(ids: $ids)), 'the registry has no declared maximum, nor does the id list');
    }

    public function test_get_by_id_returns_the_language_with_its_settings(): void
    {
        $this->language(self::D + 1, 'ZX Arabic Two', 'zxa', true, null);
        $this->settings(self::D + 1, 'rtl', '/i/zxa.svg', 7);

        $entry = $this->reader->getById(self::D + 1);

        self::assertNotNull($entry);
        self::assertSame(self::D + 1, $entry->id);
        self::assertSame('ZX Arabic Two', $entry->name);
        self::assertSame('zxa', $entry->code);
        self::assertTrue($entry->isActive);
        self::assertNull($entry->fallbackLanguageId);
        self::assertNull($entry->updatedAt);
        self::assertSame('/i/zxa.svg', $entry->icon);
        self::assertSame('rtl', $entry->direction);
        self::assertSame(7, $entry->sortOrder);
        self::assertTrue($entry->hasSettings());
    }

    public function test_get_by_id_of_a_language_without_settings_has_no_settings_fields(): void
    {
        $entry = $this->reader->getById(self::D);

        self::assertNotNull($entry);
        self::assertNull($entry->icon);
        self::assertNull($entry->direction);
        self::assertNull($entry->sortOrder);
        self::assertFalse($entry->hasSettings());
    }

    public function test_a_null_icon_does_not_mean_there_is_no_settings_row(): void
    {
        $this->language(self::D + 20, 'ZX Null Icon', 'zxi1', true, null);
        $this->language(self::D + 21, 'ZX Empty Icon', 'zxi2', true, null);
        $this->settings(self::D + 20, 'ltr', null, 4);
        $this->settings(self::D + 21, 'rtl', '', 5);

        foreach ([$this->reader->getById(self::D + 20), $this->reader->getById(self::D + 21)] as $entry) {
            self::assertNotNull($entry);
            self::assertNull($entry->icon, 'a NULL or empty stored icon is null');
            self::assertTrue($entry->hasSettings(), 'the settings row exists');
            self::assertNotNull($entry->direction);
            self::assertNotNull($entry->sortOrder);
        }
    }

    public function test_an_inactive_language_is_still_found_by_id_and_an_unknown_or_impossible_id_is_null(): void
    {
        self::assertFalse($this->reader->getById(self::C)?->isActive);
        self::assertNull($this->reader->getById(self::D + 999));
        self::assertNull($this->reader->getById(0));
        self::assertNull($this->reader->getById(-1));
    }

    public function test_a_stored_row_that_cannot_be_read_raises(): void
    {
        $this->language(self::D + 50, '', 'zxbad', true, null);

        $this->expectException(LanguageStorageException::class);

        $this->reader->search(new LanguageSearchCriteria(ids: [self::D + 50]));
    }

    public function test_get_by_id_of_a_stored_row_that_cannot_be_read_raises(): void
    {
        $this->language(self::D + 51, '', 'zxbad2', true, null);

        try {
            $this->reader->getById(self::D + 51);
            self::fail('getById must raise for an unreadable row');
        } catch (LanguageStorageException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(LanguageStorageException::class);

        $this->reader->getByCode('ZXBAD2');
    }

    public function test_a_failing_statement_is_the_connections_exception_or_a_storage_exception_by_error_mode(): void
    {
        foreach ([PDO::ERRMODE_EXCEPTION => PDOException::class, PDO::ERRMODE_SILENT => LanguageStorageException::class] as $mode => $expected) {
            $reader = new PdoLanguageSearchReader($this->connectionWithoutTables($mode));
            $reads = [
                'search' => fn() => $reader->search(new LanguageSearchCriteria()),
                'count' => fn() => $reader->count(new LanguageSearchCriteria()),
                'getById' => fn() => $reader->getById(1),
                'getByCode' => fn() => $reader->getByCode('en'),
                'codes' => fn() => $reader->count(new LanguageSearchCriteria(codes: ['en'])),
            ];

            foreach ($reads as $name => $read) {
                try {
                    $read();
                    self::fail($name . ' must fail on a database without the tables (mode ' . $mode . ')');
                } catch (\Throwable $e) {
                    self::assertInstanceOf($expected, $e, $name . ' in mode ' . $mode);
                }
            }
        }
    }

    private function language(int $id, string $name, string $code, bool $active, ?int $fallback): void
    {
        $this->pdo->prepare('INSERT INTO maa_language_core_languages (id, name, code, is_active, fallback_language_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $name, $code, $active ? 1 : 0, $fallback]);
    }

    private function settings(int $languageId, string $direction, ?string $icon, int $sortOrder): void
    {
        $this->pdo->prepare('INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order) VALUES (?, ?, ?, ?)')
            ->execute([$languageId, $direction, $icon, $sortOrder]);
    }

    private function connectionWithoutTables(int $mode): PDO
    {
        return IntegrationDatabase::informationSchema($mode);
    }
}
