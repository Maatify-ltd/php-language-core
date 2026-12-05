<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Management\Criteria;

use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;

/**
 * Filters and order of `LanguageSearchReaderInterface`. Every filter is optional and the supplied ones are combined
 * with AND; the default matches every language, ordered by id.
 *
 * - `ids`: the language ids to keep (a list of positive PHP ints, with no declared count cap). Duplicates do not
 *   multiply results. The PDO reader preserves these integers using a bound JSON array for a list beyond the native
 *   parameter budget; ordinary lists keep named placeholders. Server packet and resource limits still apply.
 * - `code`: equality under the column collation (case-insensitive with the shipped `utf8mb4_unicode_ci` schema),
 *   not substring or wildcard matching. A null code omits this filter. `search`, `count` and `searchPage` share
 *   this predicate; returned entries keep the stored code and casing. `codeContains`, `nameContains`: a literal fragment of the code or name; `%` and `_` in the
 *   fragment are ordinary characters, not wildcards. `text`: a literal fragment found in the name OR the code. Case
 *   and accent sensitivity follow the column collation, as for any comparison in the database.
 * - `isActive`, `direction`: the stored flag and the settings direction (a language without settings never matches a
 *   direction).
 * - `requireSettings`: keep only languages that have a settings row.
 *
 * Text values are used exactly as supplied (nothing is trimmed); an empty string is refused.
 *
 * @throws LanguageCoreInvalidArgumentException when a filter is invalid
 */
final readonly class LanguageSearchCriteria
{
    /** @var list<int> */
    public array $ids;

    /**
     * @param array<mixed> $ids the language ids to keep; the constructor refuses anything but a list of positive integers
     */
    public function __construct(
        array $ids = [],
        public ?string $code = null,
        public ?string $codeContains = null,
        public ?string $nameContains = null,
        public ?string $text = null,
        public ?bool $isActive = null,
        public ?TextDirectionEnum $direction = null,
        public bool $requireSettings = false,
        public LanguageSearchOrderEnum $order = LanguageSearchOrderEnum::ById,
    ) {
        if (!array_is_list($ids)) {
            throw new LanguageCoreInvalidArgumentException('ids', 'must be a list of ids');
        }

        $validated = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new LanguageCoreInvalidArgumentException('ids', 'every id must be a positive integer');
            }
            $validated[] = $id;
        }
        $this->ids = $validated;

        self::requireNonEmpty($code, 'code');
        self::requireNonEmpty($codeContains, 'code fragment');
        self::requireNonEmpty($nameContains, 'name fragment');
        self::requireNonEmpty($text, 'text');
    }

    private static function requireNonEmpty(?string $value, string $field): void
    {
        if ($value === '') {
            throw new LanguageCoreInvalidArgumentException($field, 'must not be empty');
        }
    }
}
