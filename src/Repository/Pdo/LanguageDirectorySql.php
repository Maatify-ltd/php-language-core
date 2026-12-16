<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;

/**
 * The SQL shared by the operational read implementations and the Consumer directory reader: one select list, one FROM,
 * filtered COUNT and unfiltered COUNT_ALL, the WHERE built from `LanguageSearchCriteria` (every value bound, nothing
 * concatenated except fixed fragments and integers), the fixed ORDER BY of each `LanguageSearchOrderEnum` case
 * (`BySortOrderThenName` uses position, then name, then id; `BySortOrderThenId` uses position then id; settings-less
 * rows last in both position orders only), and the pagination descriptor for the shared `PdoPaginator`.
 *
 * @internal
 */
final class LanguageDirectorySql
{
    /** MySQL/MariaDB native prepared statements allow at most 65535 parameters, including the paginator's two. */
    private const int NATIVE_PARAMETER_LIMIT = 65535;
    private const int PAGE_PARAMETERS = 2;

    public const string SELECT = '
        SELECT
            l.id,
            l.name,
            l.code,
            l.is_active,
            l.fallback_language_id,
            l.created_at,
            l.updated_at,
            s.icon,
            s.direction,
            s.sort_order
        FROM maa_language_core_languages l
        LEFT JOIN maa_language_core_language_settings s
            ON s.language_id = l.id';

    public const string COUNT = '
        SELECT COUNT(*) AS n
        FROM maa_language_core_languages l
        LEFT JOIN maa_language_core_language_settings s
            ON s.language_id = l.id';

    /** Every language of the registry, whatever the filters: the `total` of a page. */
    public const string COUNT_ALL = 'SELECT COUNT(*) AS n FROM maa_language_core_languages';

    private function __construct() {}

    /**
     * The pagination shape of `searchPage`: the sort keys a request may choose (a request can select a key, never
     * supply an identifier), the default `sort_order` ascending and `id` ascending as the tie-breaker that makes
     * every sort by another key total (a sort by `id` is total by itself and takes the chosen direction alone). Page size bounds and default are the paginator's own (20, 1..200).
     */
    public static function paginationConfig(): PaginationConfig
    {
        return new PaginationConfig(
            sortWhitelist: new SortWhitelist([
                'id' => 'l.id',
                'code' => 'l.code',
                'name' => 'l.name',
                'sort_order' => 's.sort_order',
                'is_active' => 'l.is_active',
            ]),
            defaultSortBy: 'sort_order',
            defaultSortDirection: SortDirectionEnum::Asc,
            tieBreakerSortBy: 'id',
            tieBreakerDirection: SortDirectionEnum::Asc,
        );
    }

    /**
     * Keeps ordinary id and code lists as named placeholders. When the two lists together exceed the native parameter
     * budget (all filters plus the two page bindings), each non-empty list is bound as one JSON array and tested by IN
     * over JSON_TABLE: the ids as integers, the codes as JSON strings unquoted to `utf8mb4` text of the full length,
     * which compares as a coercible value under the code column's own collation, exactly as a bound code does. When
     * both lists are JSON, each is read through its own DISTINCT derived table, which MySQL and MariaDB materialize
     * instead of merging: two merged JSON_TABLE semi-joins would be joined to each other first, a cross product of the
     * two lists. This is a representation switch, not an input cap; duplicates never multiply rows. Count and data
     * share this predicate, whatever the caller's prepare mode. Packet, memory and server resource limits still apply.
     *
     * @return array{0: string, 1: array<string, string|int|null>} the WHERE clause (empty or starting with `WHERE`) and its parameters
     */
    public static function where(LanguageSearchCriteria $criteria): array
    {
        $conditions = [];
        $parameters = [];

        if ($criteria->code !== null) {
            $conditions[] = 'l.code = :code';
            $parameters['code'] = $criteria->code;
        }

        if ($criteria->codeContains !== null) {
            $conditions[] = "l.code LIKE :code_fragment ESCAPE '!'";
            $parameters['code_fragment'] = self::contains($criteria->codeContains);
        }

        if ($criteria->nameContains !== null) {
            $conditions[] = "l.name LIKE :name_fragment ESCAPE '!'";
            $parameters['name_fragment'] = self::contains($criteria->nameContains);
        }

        if ($criteria->text !== null) {
            $conditions[] = "(l.name LIKE :text_name ESCAPE '!' OR l.code LIKE :text_code ESCAPE '!')";
            $parameters['text_name'] = self::contains($criteria->text);
            $parameters['text_code'] = self::contains($criteria->text);
        }

        if ($criteria->isActive !== null) {
            $conditions[] = 'l.is_active = :is_active';
            $parameters['is_active'] = $criteria->isActive ? 1 : 0;
        }

        if ($criteria->direction !== null) {
            $conditions[] = 's.direction = :direction';
            $parameters['direction'] = $criteria->direction->value;
        }

        if ($criteria->requireSettings) {
            $conditions[] = 's.language_id IS NOT NULL';
        }

        $listed = count($criteria->ids) + count($criteria->codes);
        $json = $listed > self::NATIVE_PARAMETER_LIMIT - self::PAGE_PARAMETERS - count($parameters);
        $bothJson = $json && $criteria->ids !== [] && $criteria->codes !== [];

        if ($criteria->codes !== []) {
            if ($json) {
                array_unshift($conditions, $bothJson
                    ? 'l.code IN (SELECT code FROM (SELECT DISTINCT JSON_UNQUOTE(codes_json.code) AS code FROM JSON_TABLE(:codes_json, \'$[*]\' COLUMNS (code JSON PATH \'$\')) AS codes_json) AS codes_filter)'
                    : 'l.code IN (SELECT JSON_UNQUOTE(codes_filter.code) FROM JSON_TABLE(:codes_json, \'$[*]\' COLUMNS (code JSON PATH \'$\')) AS codes_filter)');
                $parameters = ['codes_json' => json_encode($criteria->codes, JSON_THROW_ON_ERROR)] + $parameters;
            } else {
                [$placeholders, $codes] = self::placeholders('code_item', $criteria->codes);
                array_unshift($conditions, 'l.code IN (' . $placeholders . ')');
                $parameters = $codes + $parameters;
            }
        }

        if ($criteria->ids !== []) {
            if ($json) {
                array_unshift($conditions, $bothJson
                    ? 'l.id IN (SELECT id FROM (SELECT DISTINCT ids_json.id FROM JSON_TABLE(:ids_json, \'$[*]\' COLUMNS (id BIGINT PATH \'$\')) AS ids_json) AS ids_filter)'
                    : 'l.id IN (SELECT id FROM JSON_TABLE(:ids_json, \'$[*]\' COLUMNS (id BIGINT PATH \'$\')) AS ids_filter)');
                $parameters = ['ids_json' => json_encode($criteria->ids, JSON_THROW_ON_ERROR)] + $parameters;
            } else {
                [$placeholders, $ids] = self::placeholders('id', $criteria->ids);
                array_unshift($conditions, 'l.id IN (' . $placeholders . ')');
                $parameters = $ids + $parameters;
            }
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $parameters];
    }

    /**
     * The fixed `ORDER BY` clause for the given `LanguageSearchOrderEnum` case. `BySortOrderThenId` and
     * `BySortOrderThenName` place languages without a settings row (`sort_order IS NULL`) after all others, then order
     * by position ascending; `BySortOrderThenId` uses id as the tie-breaker, `BySortOrderThenName` uses name then id.
     * `searchPage` controls its own ordering through the pagination config and does not use this method.
     */
    public static function orderBy(LanguageSearchOrderEnum $order): string
    {
        return match ($order) {
            LanguageSearchOrderEnum::ById => 'ORDER BY l.id ASC',
            LanguageSearchOrderEnum::ByCode => 'ORDER BY l.code ASC, l.id ASC',
            LanguageSearchOrderEnum::BySortOrderThenId => 'ORDER BY CASE WHEN s.sort_order IS NULL THEN 1 ELSE 0 END ASC, s.sort_order ASC, l.id ASC',
            LanguageSearchOrderEnum::BySortOrderThenName => 'ORDER BY CASE WHEN s.sort_order IS NULL THEN 1 ELSE 0 END ASC, s.sort_order ASC, l.name ASC, l.id ASC',
        };
    }

    /**
     * One named placeholder per list member (`:<prefix><position>`), in input order.
     *
     * @template T of int|string
     * @param list<T> $values
     * @return array{0: string, 1: array<string, T>}
     */
    private static function placeholders(string $prefix, array $values): array
    {
        $names = [];
        $bound = [];
        foreach ($values as $position => $value) {
            $names[] = ':' . $prefix . $position;
            $bound[$prefix . $position] = $value;
        }

        return [implode(', ', $names), $bound];
    }

    /**
     * A literal-substring LIKE pattern: the escape character `!` and the wildcards `%` and `_` of the fragment lose
     * their special meaning.
     */
    private static function contains(string $fragment): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $fragment) . '%';
    }
}
