<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Enum;

/**
 * Result order of `LanguageSearchReaderInterface`. Every order ends with `id ASC`, so it is total and repeatable.
 * Orders by `sort_order` put a language without a settings row last.
 */
enum LanguageSearchOrderEnum
{
    /** `id` ascending. */
    case ById;

    /** `code` ascending, then `id`. */
    case ByCode;

    /** `sort_order` ascending, languages without settings last, then `id`. */
    case BySortOrderThenId;

    /** `sort_order` ascending, languages without settings last, then `name`, then `id`. */
    case BySortOrderThenName;
}
