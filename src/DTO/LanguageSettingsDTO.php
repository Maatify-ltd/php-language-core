<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;
use Maatify\LanguageCore\Enum\TextDirectionEnum;

/**
 * Presentation settings of one language. `sortOrder` is lower-first and not guaranteed unique.
 */
final readonly class LanguageSettingsDTO implements JsonSerializable
{
    public function __construct(
        public int $languageId,
        public TextDirectionEnum $direction,
        public ?string $icon,
        public int $sortOrder,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'languageId' => $this->languageId,
            'direction' => $this->direction->value,
            'icon' => $this->icon,
            'sortOrder' => $this->sortOrder,
        ];
    }
}
