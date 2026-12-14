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
                    self::assertStringStartsWith("WHERE l.id IN (SELECT id FROM JSON_TABLE(:ids_json, '$[*]' COLUMNS (id BIGINT PATH '$')) AS ids_filter)", $where, 'an id list alone keeps its unwrapped JSON form');
                    self::assertCount($filters ? 8 : 1, $parameters);
                    self::assertSame($criteria->ids, json_decode((string) $parameters['ids_json'], true, 512, JSON_THROW_ON_ERROR));
                }
            }
        }
    }

    public function test_small_code_lists_use_one_placeholder_per_member_after_the_ids_and_before_the_other_filters(): void
    {
        $criteria = new LanguageSearchCriteria(ids: [4, 4], code: 'aB', isActive: true, codes: ['en', 'EN', '12']);
        self::assertSame([
            'WHERE l.id IN (:id0, :id1) AND l.code IN (:code_item0, :code_item1, :code_item2) AND l.code = :code AND l.is_active = :is_active',
            ['id0' => 4, 'id1' => 4, 'code_item0' => 'en', 'code_item1' => 'EN', 'code_item2' => '12', 'code' => 'aB', 'is_active' => 1],
        ], LanguageDirectorySql::where($criteria));
        self::assertSame(['WHERE l.code IN (:code_item0)', ['code_item0' => 'x']], LanguageDirectorySql::where(new LanguageSearchCriteria(codes: ['x'])));
        self::assertSame(['', []], LanguageDirectorySql::where(new LanguageSearchCriteria(codes: [])), 'an empty list omits the filter');
    }

    /** @return array<string, array{int, int, bool}> */
    public static function combinedListSizes(): array
    {
        return [
            'split lists at the budget' => [30000, 35533, false],
            'split lists past the budget' => [30000, 35534, true],
            'codes alone at the budget' => [0, 65533, false],
            'codes alone past the budget' => [0, 65534, true],
            'ids alone at the budget' => [65533, 0, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('combinedListSizes')]
    public function test_both_lists_share_the_budget_and_switch_together(int $ids, int $codes, bool $json): void
    {
        $criteria = new LanguageSearchCriteria(ids: array_fill(0, $ids, 1), codes: array_fill(0, $codes, 'en'));
        [$where, $parameters] = LanguageDirectorySql::where($criteria);
        if (!$json) {
            self::assertStringNotContainsString('JSON_TABLE', $where);
            self::assertCount($ids + $codes, $parameters, 'the data page still has room for its two parameters');

            return;
        }
        $lists = 0 === $ids ? 1 : 2;
        self::assertSame($lists, substr_count($where, 'JSON_TABLE('));
        if ($lists === 1) {
            self::assertStringContainsString("l.code IN (SELECT JSON_UNQUOTE(codes_filter.code) FROM JSON_TABLE(:codes_json, '$[*]' COLUMNS (code JSON PATH '$')) AS codes_filter)", $where);
        } else {
            self::assertStringStartsWith(
                "WHERE l.id IN (SELECT id FROM (SELECT DISTINCT ids_json.id FROM JSON_TABLE(:ids_json, '$[*]' COLUMNS (id BIGINT PATH '$')) AS ids_json) AS ids_filter)"
                . " AND l.code IN (SELECT code FROM (SELECT DISTINCT JSON_UNQUOTE(codes_json.code) AS code FROM JSON_TABLE(:codes_json, '$[*]' COLUMNS (code JSON PATH '$')) AS codes_json) AS codes_filter)",
                $where,
                'two JSON lists are each a materialized derived table, never two merged semi-joins',
            );
            self::assertSame($criteria->ids, json_decode((string) $parameters['ids_json'], true, 512, JSON_THROW_ON_ERROR));
        }
        self::assertSame($criteria->codes, json_decode((string) $parameters['codes_json'], true, 512, JSON_THROW_ON_ERROR));
        self::assertCount($lists, $parameters);
    }

    public function test_every_filter_shares_the_budget_with_both_lists(): void
    {
        $budget = 65526;
        foreach ([$budget, $budget + 1] as $size) {
            [$where, $parameters] = LanguageDirectorySql::where(new LanguageSearchCriteria(
                ids: [1],
                code: 'ab',
                codeContains: 'a',
                nameContains: 'Alpha',
                text: 'Alpha',
                isActive: true,
                direction: TextDirectionEnum::Rtl,
                requireSettings: true,
                codes: array_fill(0, $size - 1, 'ab'),
            ));
            self::assertSame($size > $budget, str_contains($where, 'JSON_TABLE'));
            self::assertCount($size > $budget ? 9 : 65533, $parameters);
        }
    }

    public function test_json_preserves_every_code_as_a_full_string(): void
    {
        $codes = array_merge(array_fill(0, 65534, 'en'), ['0123', '1e2', '12', 'ß', '"q"\\', str_repeat('z', 300), '😀']);
        [, $parameters] = LanguageDirectorySql::where(new LanguageSearchCriteria(codes: $codes));
        $decoded = json_decode((string) $parameters['codes_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($codes, $decoded, 'strict: every member decodes back to the same string, with no numeric conversion, truncation or escaping loss');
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
