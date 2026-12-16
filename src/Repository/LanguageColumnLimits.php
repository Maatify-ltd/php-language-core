<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;

/**
 * The unsigned INT range of stored identities (0..4294967295), signed INT `sort_order`, and text-column limits (`name` 64, `code` 16, `icon` 255, valid UTF-8).
 * Raw repository writes check these before SQL in every `sql_mode`, preventing non-strict clipping and strict driver
 * range/length errors. A computed next sort position is checked after the persistence engine reads the maximum,
 * before the service starts writing. The caller classifies that storage-capacity failure separately from bad input.
 * The format rules (a code's letters and hyphens, a blank name) stay with the Commands and the service. For text columns, the additional
 * boundary rule is the literal empty string: `name()` and `code()` refuse it because such a stored row
 * cannot be read; nothing is trimmed or expanded, and `icon()` still accepts an empty string.
 *
 * @internal
 */
final class LanguageColumnLimits
{
    public const int NAME = 64;
    public const int CODE = 16;
    public const int ICON = 255;
    /** Decimal text keeps the SQL upper bound representable on 32-bit PHP. */
    public const string UNSIGNED_ID_MAX = '4294967295';
    public const int SORT_ORDER_MIN = -2147483647 - 1;
    public const int SORT_ORDER_MAX = 2147483647;

    private function __construct() {}

    /**
     * Checks only the storage range of an unsigned INT identity, including zero; no existence or positivity policy.
     * Decimal comparison avoids representing the SQL upper bound as a PHP int on 32-bit platforms.
     *
     * @throws LanguageCoreInvalidArgumentException before SQL when the stored value is outside 0..4294967295
     */
    public static function unsignedIdentity(string $field, int $value): void
    {
        $decimal = (string) $value;
        $length = strlen($decimal);
        $maximumLength = strlen(self::UNSIGNED_ID_MAX);
        if ($value < 0 || $length > $maximumLength || ($length === $maximumLength && strcmp($decimal, self::UNSIGNED_ID_MAX) > 0)) {
            throw new LanguageCoreInvalidArgumentException($field, 'must be between 0 and ' . self::UNSIGNED_ID_MAX);
        }
    }

    /** Whether a position fits the package-owned signed INT column, independently of PHP's integer width. */
    public static function sortOrderFits(int $sortOrder): bool
    {
        return $sortOrder >= self::SORT_ORDER_MIN && $sortOrder <= self::SORT_ORDER_MAX;
    }

    /**
     * Refuses a raw position outside the column before SQL; zero and negative positions remain valid.
     *
     * @throws LanguageCoreInvalidArgumentException
     */
    public static function sortOrder(int $sortOrder): void
    {
        if (!self::sortOrderFits($sortOrder)) {
            throw new LanguageCoreInvalidArgumentException('sort_order', 'must be between ' . self::SORT_ORDER_MIN . ' and ' . self::SORT_ORDER_MAX);
        }
    }

    /**
     * Rejects the literal empty name (a row with an empty name is unreadable) as well as the size/encoding limit.
     *
     * @throws LanguageCoreInvalidArgumentException
     */
    public static function name(string $name): void
    {
        if ($name === '') {
            throw new LanguageCoreInvalidArgumentException('name', 'must not be empty');
        }

        self::check('name', $name, self::NAME);
    }

    /**
     * Rejects the literal empty code (a row with an empty code is unreadable) as well as the size/encoding limit.
     *
     * @throws LanguageCoreInvalidArgumentException
     */
    public static function code(string $code): void
    {
        if ($code === '') {
            throw new LanguageCoreInvalidArgumentException('code', 'must not be empty');
        }

        self::check('code', $code, self::CODE);
    }

    /**
     * Accepts `null` and an empty string; validates non-null values for UTF-8 encoding and character count (at most
     * {@see self::ICON} UTF-8 characters, not bytes). Throws before SQL.
     *
     * @throws LanguageCoreInvalidArgumentException
     */
    public static function icon(?string $icon): void
    {
        if ($icon !== null) {
            self::check('icon', $icon, self::ICON);
        }
    }

    /**
     * Validates UTF-8 encoding and character count (at most `$maximum` UTF-8 characters, not bytes). Throws before SQL.
     *
     * @throws LanguageCoreInvalidArgumentException
     */
    private static function check(string $field, string $value, int $maximum): void
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException($field, 'must be valid UTF-8');
        }

        if (mb_strlen($value, 'UTF-8') > $maximum) {
            throw new LanguageCoreInvalidArgumentException($field, 'must be at most ' . $maximum . ' characters');
        }
    }
}
