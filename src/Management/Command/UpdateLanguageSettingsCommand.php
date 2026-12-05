<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Management\Command;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;

/**
 * Intent to replace the presentation settings (direction and icon) of a language.
 */
final readonly class UpdateLanguageSettingsCommand
{
    /**
     * @param int $languageId the language whose settings are replaced: a positive id (an unknown id is the service's `LanguageNotFoundException`)
     * @param TextDirectionEnum $direction the new text direction
     * @param string|null $icon the new icon, replacing the stored one as a whole: valid UTF-8, at most 255 characters, stored as supplied; `null` clears it
     *
     * @throws LanguageCoreInvalidArgumentException when the id is below 1 or the icon is not valid UTF-8 or is longer than 255 characters
     */
    public function __construct(
        public int $languageId,
        public TextDirectionEnum $direction,
        public ?string $icon,
    ) {
        if ($languageId < 1) {
            throw new LanguageCoreInvalidArgumentException('language id', 'must be a positive integer');
        }
        if ($icon !== null && !mb_check_encoding($icon, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException('icon', 'must be valid UTF-8');
        }
        if ($icon !== null && mb_strlen($icon, 'UTF-8') > 255) {
            throw new LanguageCoreInvalidArgumentException('icon', 'must be at most 255 characters');
        }
    }
}
