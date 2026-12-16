<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;

/**
 * The one place where stored rows become DTOs. Required for every language row: `name`, `code`, `created_at` as
 * non-empty strings; `id` as a positive integer; `is_active` flag; `fallback_language_id` nullable but positive if
 * supplied; `direction` as a valid `TextDirectionEnum` backing value when present. No full column-range, UTF-8 or
 * cross-field validation: `sort_order` fits PHP int losslessly; the schema owns the storage range. Nullable base-row
 * fields (`fallback_language_id`, `updated_at`) and optional join fields (`icon`, `direction` from settings,
 * `sort_order`) default to `null` when absent or unjoined. An empty `icon` is normalised to `null` in `language()`
 * and `directoryEntry()`; `settings()` returns the icon exactly as stored.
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
     * Settings row: positive `language_id`, valid `direction` enum, lossless integer `sort_order`, nullable raw `icon`
     * (empty string is stored and returned as-is); missing or invalid required fields raise `LanguageStorageException`.
     *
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

    /** Returns `null` for an empty string; otherwise the value unchanged. */
    private static function emptyAsNull(?string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /** Accepts the exact backing value of `TextDirectionEnum` (`ltr` or `rtl`); throws `LanguageStorageException` on any other value. */
    private static function direction(mixed $value, string $table): TextDirectionEnum
    {
        $direction = is_string($value) ? TextDirectionEnum::tryFrom($value) : null;

        if ($direction === null) {
            throw LanguageStorageException::unreadableRow($table);
        }

        return $direction;
    }
}
