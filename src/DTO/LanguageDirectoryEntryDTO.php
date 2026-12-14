<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;

/**
 * A language as the Consumer reads `findActiveById`, `findActiveByCode`, `listActive` and `findDefaultActive`, and the
 * Management reads `search`, `getById`, `getByCode` and the entries of `searchPage`, return it: the identity row together with its settings row (`listActiveForSelect` returns
 * `LanguageDTO` items instead, which have no `sortOrder`).
 * `direction` and `sortOrder` come from columns that are `NOT NULL`, so they are `null` exactly when the language has
 * no settings row (`hasSettings()` is then `false`); `direction` is the raw `ltr` or `rtl` string. `icon` is a nullable
 * column: it is `null` when there is no settings row, when the settings row stores no icon, and when the stored icon is
 * an empty string (read as `null`, as in `LanguageDTO`), so `null` does not tell the three apart; use `hasSettings()`.
 * `createdAt` is the database timestamp text; `updatedAt` is `null` until the first update.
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
