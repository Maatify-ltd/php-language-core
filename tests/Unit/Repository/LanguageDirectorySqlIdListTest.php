<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Repository\Pdo\LanguageDirectorySql;
use PHPUnit\Framework\TestCase;

/** SQL/binding compatibility of ordinary lists and the complete filter-plus-page budget at the representation boundary. */
final class LanguageDirectorySqlIdListTest extends TestCase
{
    public function test_small_and_empty_lists_keep_the_original_sql_and_bindings(): void
    {
        $criteria = new LanguageSearchCriteria(ids: [9, 2, 9], code: 'aB', text: 'x%_', isActive: false, direction: TextDirectionEnum::Rtl, requireSettings: true);
        self::assertSame([
            "WHERE l.id IN (:id0, :id1, :id2) AND l.code = :code AND (l.name LIKE :text_name ESCAPE '!' OR l.code LIKE :text_code ESCAPE '!') AND l.is_active = :is_active AND s.direction = :direction AND s.language_id IS NOT NULL",
            ['id0' => 9, 'id1' => 2, 'id2' => 9, 'code' => 'aB', 'text_name' => '%x!%!_%', 'text_code' => '%x!%!_%', 'is_active' => 0, 'direction' => 'rtl'],
        ], LanguageDirectorySql::where($criteria));
        self::assertSame([9, 2, 9], $criteria->ids, 'neither sorting nor deduplication changes caller criteria');
        self::assertSame(['', []], LanguageDirectorySql::where(new LanguageSearchCriteria()));
        self::assertSame(['WHERE l.is_active = :is_active', ['is_active' => 1]], LanguageDirectorySql::where(new LanguageSearchCriteria(isActive: true)));
    }

    public function test_every_filter_and_both_page_bindings_count_towards_the_switch(): void
    {
        foreach ([false, true] as $filters) {
            $budget = $filters ? 65526 : 65533;
            foreach ([$budget, $budget + 1] as $size) {
                $criteria = new LanguageSearchCriteria(
                    ids: array_fill(0, $size, 1),
                    code: $filters ? 'ab' : null,
                    codeContains: $filters ? 'a' : null,
                    nameContains: $filters ? 'Alpha' : null,
                    text: $filters ? 'Alpha' : null,
                    isActive: $filters ? true : null,
                    direction: $filters ? TextDirectionEnum::Rtl : null,
                    requireSettings: $filters,
                );
                [$where, $parameters] = LanguageDirectorySql::where($criteria);
                if ($size === $budget) {
                    self::assertStringNotContainsString('JSON_TABLE', $where);
                    self::assertCount(65533, $parameters, 'the data page has room for its two parameters');
                } else {
                    self::assertStringContainsString('JSON_TABLE(:ids_json', $where);
                    self::assertCount($filters ? 8 : 1, $parameters);
                    self::assertSame($criteria->ids, json_decode((string) $parameters['ids_json'], true, 512, JSON_THROW_ON_ERROR));
                }
            }
        }
    }

    public function test_json_preserves_positive_php_integers_without_float_conversion(): void
    {
        $ids = array_fill(0, 65534, 1);
        $ids[] = PHP_INT_MAX;
        if (PHP_INT_SIZE === 8) {
            $ids[] = (int) '4294967296';
        }
        [$where, $parameters] = LanguageDirectorySql::where(new LanguageSearchCriteria(ids: $ids));
        self::assertSame(1, substr_count($where, ':ids_json'));
        self::assertSame(['ids_json' => json_encode($ids, JSON_THROW_ON_ERROR)], $parameters);
        self::assertSame($ids, json_decode((string) $parameters['ids_json'], true, 512, JSON_THROW_ON_ERROR));
    }
}
