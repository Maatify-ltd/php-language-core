<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;

/**
 * A joined language-and-settings read model returned by Consumer directory queries and Management read operations.
 * The identity row is joined with its settings row; `listActiveForSelect` returns `LanguageDTO` items instead, which
 * carry no `sortOrder`.
 *
 * The constructor holds the passed values and applies no validation or normalization; it may carry arbitrary values
 * permitted by its signature. In mapped joined rows: `direction` and `sortOrder` come from `NOT NULL` columns and are
 * `null` exactly when no settings row was joined (`hasSettings()` is then `false`); `direction` is the raw `ltr` or
 * `rtl` string; `icon` is `null` when there is no settings row, when the settings row stores no icon, and when the
 * stored icon is an empty string (the mapper reads an empty icon as `null`); `null` alone does not distinguish the
 * three cases — use `hasSettings()`; `sortOrder` is signed, lower-first and not guaranteed unique; `createdAt` is the
 * database timestamp text; `updatedAt` is `null` until the first update and carries no promise that a no-op update
 * changes it; `fallbackLanguageId` is `null` when no fallback is configured. `hasSettings()` is a pure PHP predicate
 * on joined settings presence: `true` when `direction` is non-null, `false` when no settings row was joined. It does
 * not test `icon`: within a present settings row a null and an empty icon are both normalized to `null` in `icon` and
 * are indistinguishable from each other by that field alone.
 */
final readonly class LanguageDirectoryEntryDTO implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $name,
        public string $code,
        public bool $isActive,
        public ?int $fallbackLanguageId,
        public string $createdAt,
        public ?string $updatedAt,
        public ?string $icon,
        public ?string $direction,
        public ?int $sortOrder,
    ) {}

    public function hasSettings(): bool
    {
        return $this->direction !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'isActive' => $this->isActive,
            'fallbackLanguageId' => $this->fallbackLanguageId,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'icon' => $this->icon,
            'direction' => $this->direction,
            'sortOrder' => $this->sortOrder,
        ];
    }
}
