<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * `LanguageManagementService::createLanguage` received a non-positive id from the repository's `create` method, or a
 * custom `createBoundary` returned anything other than a positive integer. The PDO implementation never returns an
 * invalid id (a failed INSERT raises instead), so this exception reaches a caller only through another implementation
 * of the repository contract or a custom boundary. System category, error code `LANGUAGE_CREATE_FAILED`.
 */
final class LanguageCreateFailedException extends LanguageCoreSystemException
{
    public function __construct()
    {
        parent::__construct('Failed to create language.');
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageCreateFailed;
    }
}
