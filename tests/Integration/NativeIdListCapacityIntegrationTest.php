<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/** Native parameter capacity depends on input ids and every filter/page binding, not on the number of stored rows. */
final class NativeIdListCapacityIntegrationTest extends MariaDbTestCase
{
    /** @return array<string, array{int, bool, string}> */
    public static function reads(): array
    {
        return [
            'oversized search' => [65536, false, 'search'],
            'oversized count' => [65536, false, 'count'],
            'oversized filtered page count' => [65536, false, 'page'],
            'page adds two parameters after a successful count' => [65534, false, 'page'],
            'text adds two plus two page parameters' => [65532, true, 'page'],
        ];
    }

    #[DataProvider('reads')]
    public function test_large_input_lists_work_on_a_native_connection(int $size, bool $text, string $operation): void
    {
        $id = $this->addLanguage('Needle', 'ne');
        self::assertSame(1, $id);
        $this->addSettings($id, sortOrder: 1);
        $pdo = IntegrationDatabase::another();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        self::assertFalse($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'prove the actual native connection mode');
        $reader = new PdoLanguageSearchReader($pdo);
        $criteria = new LanguageSearchCriteria(ids: range(1, $size), text: $text ? 'Needle' : null);
        if ($size < 65536) {
            self::assertSame(1, $reader->count($criteria), 'the filtered count fits and has a match before the data page');
        }

        if ($operation === 'count') {
            self::assertSame(1, $reader->count($criteria));
        } elseif ($operation === 'search') {
            self::assertSame([$id], array_column($reader->search($criteria), 'id'));
        } else {
            $page = $reader->searchPage($criteria, new PageRequest(page: 1, perPage: 1));
            self::assertSame([1, 1, 1, 1], [$page->total, $page->filtered, $page->page, $page->perPage]);
            self::assertSame([$id], array_column($page->data, 'id'));
        }
        self::assertFalse($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'the reader must not change caller configuration');
    }

    /** @return array<string, array{int, int, string}> */
    public static function codeReads(): array
    {
        return [
            'oversized codes search' => [0, 65536, 'search'],
            'oversized codes count' => [0, 65536, 'count'],
            'oversized codes page' => [0, 65536, 'page'],
            'codes fill the budget with the page parameters' => [0, 65533, 'page'],
            'mixed lists fill the budget together' => [30000, 35533, 'page'],
            'mixed lists one beyond the budget' => [30000, 35534, 'page'],
        ];
    }

    #[DataProvider('codeReads')]
    public function test_large_code_and_mixed_lists_work_on_a_native_connection(int $ids, int $codes, string $operation): void
    {
        $id = $this->addLanguage('Needle', 'ne');
        $this->addSettings($id, sortOrder: 1);
        $this->addLanguage('Other', 'ot');
        $pdo = IntegrationDatabase::another();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        self::assertFalse($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'prove the actual native connection mode');
        $reader = new PdoLanguageSearchReader($pdo);
        $list = array_merge(['NE'], array_map(static fn(int $n): string => 'x' . $n, range(1, $codes - 1)));
        $criteria = new LanguageSearchCriteria(ids: $ids === 0 ? [] : array_merge([$id], array_fill(0, $ids - 1, $id)), codes: $list);

        if ($operation === 'count') {
            self::assertSame(1, $reader->count($criteria));
        } elseif ($operation === 'search') {
            self::assertSame(['ne'], array_column($reader->search($criteria), 'code'));
        } else {
            $page = $reader->searchPage($criteria, new PageRequest(page: 1, perPage: 1));
            self::assertSame([2, 1, 1, 1], [$page->total, $page->filtered, $page->page, $page->perPage]);
            self::assertSame([$id], array_column($page->data, 'id'));
        }
        self::assertFalse($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'the reader must not change caller configuration');
    }
}
