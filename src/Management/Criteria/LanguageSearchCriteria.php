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
 * - `ids`: the language ids to keep (a list of positive PHP ints, with no declared count cap). An empty list omits
 *   this predicate. Duplicates do not multiply results. The PDO reader switches every nonempty list to a single bound JSON array when the
 *   combined native parameter budget (ids + codes + other filter bindings + two reserved page bindings) is exceeded;
 *   lists within the budget keep named placeholders. Server packet and resource limits still apply.
 * - `code`: equality under the column collation (case-insensitive with the shipped `utf8mb4_unicode_ci` schema),
 *   not substring or wildcard matching. A `null` code omits this filter. `search`, `count` and `searchPage` share
 *   this predicate; returned entries keep the stored code and casing. `codeContains`, `nameContains`: a literal
 *   fragment of the code or name; `%` and `_` in the fragment are ordinary characters, not wildcards. `text`: a
 *   literal fragment found in the name OR the code. Case and accent sensitivity follow the column collation, as for
 *   any comparison in the database. `null` omits each scalar filter; a literal empty string is refused (the
 *   constructor throws). Scalar string filters are used exactly as supplied; they do not validate encoding.
 * - `codes`: the language codes to keep (a list of non-empty, valid UTF-8 strings, with no declared count cap): a
 *   language matches when its code equals any of them under the column collation, as `code` does. Values are kept as
 *   supplied (no trimming, case folding, format check, numeric conversion or truncation). Duplicates do not multiply
 *   results. The list is combined with AND with every other filter, `ids` and `code` included. An empty list omits
 *   this predicate. Like `ids`, every nonempty list switches to a single bound JSON array of strings compared under the
 *   same collation when the combined native parameter budget is exceeded; server packet and resource limits still apply.
 * - `isActive`: `null` omits this filter; `true` keeps only active languages; `false` keeps only inactive ones (a
 *   filter, not an omission). `direction`: `null` omits this filter; a language without a settings row never matches
 *   a non-null direction. `requireSettings`: `true` keeps only languages that have a settings row; `false` adds no
 *   filter.
 * - `order`: the sort order for non-paged `search` only; `count` ignores the ordering field regardless of what it
 *   is set to; a paged request (`searchPage`) controls its own order independently of this field.
 *
 */
final readonly class LanguageSearchCriteria
{
    /** @var list<int> */
    public array $ids;

    /** @var list<string> */
    public array $codes;

    /**
     * @param array<mixed> $ids the language ids to keep; the constructor refuses anything but a list of positive integers
     * @param array<mixed> $codes the language codes to keep; the constructor refuses anything but a list of non-empty, valid UTF-8 strings
     * @throws LanguageCoreInvalidArgumentException when any argument is invalid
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
        array $codes = [],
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

        if (!array_is_list($codes)) {
            throw new LanguageCoreInvalidArgumentException('codes', 'must be a list of codes');
        }

        $validatedCodes = [];
        foreach ($codes as $listed) {
            if (!is_string($listed) || $listed === '' || !mb_check_encoding($listed, 'UTF-8')) {
                throw new LanguageCoreInvalidArgumentException('codes', 'every code must be a non-empty valid UTF-8 string');
            }
            $validatedCodes[] = $listed;
        }
        $this->codes = $validatedCodes;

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
