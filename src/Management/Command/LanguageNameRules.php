<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Management\Command;

/**
 * The one rule for a display name that shows nothing, shared by `CreateLanguageCommand` and
 * `LanguageManagementService::updateLanguageName` so the two cannot drift apart.
 *
 * @internal
 */
final class LanguageNameRules
{
    /**
     * Separators (`Z`: no-break and ideographic spaces), controls (`Cc`: tab, newline), format characters (`Cf`:
     * zero-width space) and the Unicode Default_Ignorable_Code_Point set (variation selectors, the combining grapheme
     * joiner, the Hangul fillers). Combining marks as such (`M`) are not refused: a mark after a letter is part of a
     * visible name.
     */
    private const string INVISIBLE_ONLY = '/^[\p{Z}\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}]*$/Du';

    private function __construct() {}

    /**
     * Whether a valid UTF-8 name is empty or made only of characters that render as nothing; `trim()` removes ASCII
     * whitespace only, so a name of a no-break space or a zero-width space would pass it.
     */
    public static function isBlank(string $name): bool
    {
        return preg_match(self::INVISIBLE_ONLY, $name) === 1;
    }
}
