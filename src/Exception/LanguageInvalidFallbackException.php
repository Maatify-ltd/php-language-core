<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * A fallback link was refused: a language made its own fallback, or a link that would close a fallback cycle (the
 * chain of links stored from the new fallback comes back to the language). Business-rule category, error code
 * `INVALID_LANGUAGE_FALLBACK`.
 */
final class LanguageInvalidFallbackException extends LanguageCoreException
{
    /**
     * @param int $languageId the language that was given the refused fallback
     * @param int|null $fallbackLanguageId the refused fallback when the link would close a cycle; `null` when the
     *                                     language was made its own fallback
     */
    public function __construct(int $languageId, ?int $fallbackLanguageId = null)
    {
        parent::__construct(
            $fallbackLanguageId === null
                ? sprintf('Language %d cannot be its own fallback.', $languageId)
                : sprintf('Language %d cannot have language %d as its fallback: the fallback chain would come back to it.', $languageId, $fallbackLanguageId),
        );
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::InvalidLanguageFallback;
    }
}
