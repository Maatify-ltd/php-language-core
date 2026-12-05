<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;

/**
 * The one place where stored rows become DTOs. Every column is read exactly as stored: nothing is coerced, defaulted
 * or turned into `null` to hide a bad value. A value the column type allows but the package does not (an `is_active`
 * other than 0 or 1, a `direction` that is not `ltr` or `rtl`, such as the empty ENUM value of a non-strict insert,
 * a non-canonical number) raises `LanguageStorageException`. The one normalization is deliberate and unchanged from
 * before: in a `LanguageDTO` an empty `icon` is read as `null` (the Admin Kernel accepts an empty string to clear an
 * icon, and no consumer distinguishes the two); `LanguageSettingsDTO` returns the icon exactly as stored.
 *
 * @internal
 */
final class LanguageRowMapper
{
    private const LANGUAGES = 'maa_language_core_languages';
    private const SETTINGS = 'maa_language_core_language_settings';

    private function __construct() {}

    /**
     * A `maa_language_core_languages` row, optionally joined with its settings row (`icon`, `direction`). A joined `direction` of `null`
     * means that the language has no settings row (the column is `NOT NULL`); a present one must be valid.
     *
     * @param array<string, mixed> $row
     * @throws LanguageStorageException
     */
    public static function language(array $row): LanguageDTO
    {
        $name = $row['name'] ?? null;
        $code = $row['code'] ?? null;
        $createdAt = $row['created_at'] ?? null;

        if (!is_string($name) || $name === '' || !is_string($code) || $code === '' || !is_string($createdAt) || $createdAt === '') {
            throw LanguageStorageException::unreadableRow(self::LANGUAGES);
        }

        $fallback = $row['fallback_language_id'] ?? null;
        $direction = $row['direction'] ?? null;

        return new LanguageDTO(
            PdoStatements::integer($row['id'] ?? null, self::LANGUAGES, 1),
            $name,
            $code,
            PdoStatements::flag($row['is_active'] ?? null, self::LANGUAGES),
            $fallback === null ? null : PdoStatements::integer($fallback, self::LANGUAGES, 1),
            $createdAt,
            PdoStatements::nullableString($row['updated_at'] ?? null, self::LANGUAGES),
            self::emptyAsNull(PdoStatements::nullableString($row['icon'] ?? null, self::LANGUAGES)),
            $direction === null ? null : self::direction($direction, self::LANGUAGES)->value,
        );
    }

    /**
     * A languages row joined with its settings row, as the operational read contracts return it (`LanguageDirectoryEntryDTO`):
     * the same validation as `language()`, plus the stored `sort_order` (`null` when there is no settings row).
     *
     * @param array<string, mixed> $row
     * @throws LanguageStorageException
     */
    public static function directoryEntry(array $row): LanguageDirectoryEntryDTO
    {
        $language = self::language($row);
        $sortOrder = $row['sort_order'] ?? null;

        return new LanguageDirectoryEntryDTO(
            $language->id,
            $language->name,
            $language->code,
            $language->isActive,
            $language->fallbackLanguageId,
            $language->createdAt,
            $language->updatedAt,
            $language->icon,
            $language->direction,
            $sortOrder === null ? null : PdoStatements::integer($sortOrder, self::SETTINGS),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @throws LanguageStorageException
     */
    public static function settings(array $row): LanguageSettingsDTO
    {
        return new LanguageSettingsDTO(
            PdoStatements::integer($row['language_id'] ?? null, self::SETTINGS, 1),
            self::direction($row['direction'] ?? null, self::SETTINGS),
            PdoStatements::nullableString($row['icon'] ?? null, self::SETTINGS),
            PdoStatements::integer($row['sort_order'] ?? null, self::SETTINGS),
        );
    }

    private static function emptyAsNull(?string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private static function direction(mixed $value, string $table): TextDirectionEnum
    {
        $direction = is_string($value) ? TextDirectionEnum::tryFrom($value) : null;

        if ($direction === null) {
            throw LanguageStorageException::unreadableRow($table);
        }

        return $direction;
    }
}
