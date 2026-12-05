<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * No language matches: an id below 1, an unknown id (the language or its fallback), or an update that matched no row.
 * Not-found category, error code `LANGUAGE_NOT_FOUND`.
 */
final class LanguageNotFoundException extends LanguageCoreNotFoundException
{
    /**
     * @param int|string $identifier the id or code that matched no language, as shown in the message
     */
    public function __construct(int|string $identifier)
    {
        parent::__construct(
            sprintf('Language not found (%s).', (string) $identifier),
        );
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageNotFound;
    }
}
