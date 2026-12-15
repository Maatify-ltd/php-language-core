<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * `LanguageManagementService::createLanguage` received no positive id from the repository's `create`. The PDO
 * implementation never returns one (a failed insert raises), so this reaches a caller through another implementation
 * of the contract or through a custom `createBoundary` whose return is non-positive. System category, error code
 * `LANGUAGE_CREATE_FAILED`.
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
