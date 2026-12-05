<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;

/**
 * A language. `icon` and `direction` are filled only when the settings row is joined; `direction` is the raw `ltr` or
 * `rtl` string. `createdAt` is the database timestamp text; `updatedAt` is `null` until the first update.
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
