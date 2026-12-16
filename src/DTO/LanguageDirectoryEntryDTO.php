<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;

/**
 * A joined language-and-settings read model returned by Consumer directory queries and Management read operations.
 * The identity row is joined with its settings row; `listActiveForSelect` returns `LanguageDTO` items instead, which
 * carry no `sortOrder`.
 *
 * The constructor holds the passed values and applies no validation or normalization. In mapped joined rows,
 * `direction` and `sortOrder` come from `NOT NULL` columns and are `null` exactly when no settings row was joined
 * (`hasSettings()` is then `false`); a manually constructed DTO may hold any value the caller passes. `direction` is
 * the raw `ltr` or `rtl` string. `icon` is `null` when there is no settings row, when the settings row stores no
 * icon, and when the stored icon is an empty string (the mapper reads an empty icon as `null`); `null` alone does not
 * distinguish the three cases — use `hasSettings()`. `hasSettings()` returns `true` when `direction` is non-null; it
 * reflects the joined state and does not query or validate a database row. `sortOrder` from a mapped row is
 * lower-first and not guaranteed unique. `createdAt` is the database timestamp text. `updatedAt` is `null` until the
 * first update and carries no promise that a no-op update changes it. `fallbackLanguageId` is `null` when no fallback
 * is configured.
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
