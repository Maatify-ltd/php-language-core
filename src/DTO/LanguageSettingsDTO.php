<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;
use Maatify\LanguageCore\Enum\TextDirectionEnum;

/**
 * Presentation settings for one language as a read model. The constructor holds the passed values and applies no
 * validation or normalization. `icon` is the raw column value: `null` when no icon is stored, or the stored string
 * including an empty string (empty icon is not mapped to `null` here). `direction` is validated and stored as a
 * {@see TextDirectionEnum}; its JSON serialization uses the enum's string value (`ltr` or `rtl`). `sortOrder` is
 * lower-first and not guaranteed unique.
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
