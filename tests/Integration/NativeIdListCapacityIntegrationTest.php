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
}
