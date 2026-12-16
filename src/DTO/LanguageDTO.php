<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;

/**
 * A language record, optionally carrying settings context. Identity-only reads (such as `LanguageRepositoryInterface`)
 * populate `icon` and `direction` as `null`; joined reads (`LanguageContextQueryInterface` and `listActiveForSelect`)
 * populate them from the settings row. The mapper normalises an empty `icon` to `null` in this DTO; `direction` is the
 * raw `ltr` or `rtl` string when present.
 *
 * The constructor holds the passed values and applies no validation or normalization; it may carry arbitrary values
 * permitted by its signature. In mapped reads: `createdAt` is the database timestamp text; `updatedAt` is `null`
 * until the first update and carries no promise that a no-op update changes it; `fallbackLanguageId` is `null` when
 * no fallback is configured.
 */
final readonly class LanguageDTO implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $name,
        public string $code,
        public bool $isActive,
        public ?int $fallbackLanguageId,
        public string $createdAt,
        public ?string $updatedAt,
        public ?string $icon = null,
        public ?string $direction = null,
    ) {}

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
        ];
    }
}
