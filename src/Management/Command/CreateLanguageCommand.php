<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Management\Command;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;

/**
 * Intent to register a new language. The code is an identity and is kept exactly as supplied:
 * an empty code, or one with surrounding whitespace, is rejected instead of being altered.
 */
final readonly class CreateLanguageCommand
{
    /** Letters and digits in groups separated by single hyphens (`en`, `en-GB`, `zh-Hant-TW`); the case is kept. */
    private const string CODE_FORMAT = '/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/D';

    /**
     * @param string $name the display name: valid UTF-8, not blank, at most 64 characters
     * @param string $code the language code, an identity stored exactly as supplied: valid UTF-8, not empty, at most 16 characters, letters and digits (A-Z, a-z, 0-9) in groups separated by single hyphens such as `en` or `ar-EG`, the case kept
     * @param TextDirectionEnum $direction the text direction of the settings row created with the language
     * @param string|null $icon a path or URL of valid UTF-8 and at most 255 characters, stored as supplied and not validated further; `null` (the default) stores no icon
     * @param bool $isActive the global activation flag of the new language (default `true`)
     * @param int|null $fallbackLanguageId the id of the fallback language, or `null` for none; a positive id here is only checked for being positive, the service checks that the language exists
     *
     * @throws LanguageCoreInvalidArgumentException when any value is outside the limits above
     */
    public function __construct(
        public string $name,
        public string $code,
        public TextDirectionEnum $direction,
        public ?string $icon = null,
        public bool $isActive = true,
        public ?int $fallbackLanguageId = null,
    ) {
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException('name', 'must be valid UTF-8');
        }
        if (!mb_check_encoding($code, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be valid UTF-8');
        }
        if ($icon !== null && !mb_check_encoding($icon, 'UTF-8')) {
            throw new LanguageCoreInvalidArgumentException('icon', 'must be valid UTF-8');
        }
        if (LanguageNameRules::isBlank($name)) {
            throw new LanguageCoreInvalidArgumentException('name', 'must not be empty');
        }
        if (mb_strlen($name, 'UTF-8') > 64) {
            throw new LanguageCoreInvalidArgumentException('name', 'must be at most 64 characters');
        }
        if (mb_strlen($code, 'UTF-8') > 16) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be at most 16 characters');
        }
        if ($icon !== null && mb_strlen($icon, 'UTF-8') > 255) {
            throw new LanguageCoreInvalidArgumentException('icon', 'must be at most 255 characters');
        }
        if (trim($code) === '' || $code !== trim($code)) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be non-empty and without surrounding whitespace');
        }
        if (preg_match(self::CODE_FORMAT, $code) !== 1) {
            throw new LanguageCoreInvalidArgumentException('code', 'must be letters and digits in groups separated by single hyphens');
        }
        if ($fallbackLanguageId !== null && $fallbackLanguageId < 1) {
            throw new LanguageCoreInvalidArgumentException('fallback language id', 'must be a positive integer');
        }
    }
}
