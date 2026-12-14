<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Enum;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * Error codes of the package, grouped by the error category they are allowed under in `LanguageCoreErrorPolicy`.
 */
enum LanguageCoreErrorCodeEnum: string implements ErrorCodeInterface
{
    // CONFLICT
    case LanguageAlreadyExists = 'LANGUAGE_ALREADY_EXISTS';

    // NOT_FOUND
    case LanguageNotFound = 'LANGUAGE_NOT_FOUND';

    // BUSINESS_RULE
    case InvalidLanguageFallback = 'INVALID_LANGUAGE_FALLBACK';

    // SYSTEM
    case LanguageCreateFailed = 'LANGUAGE_CREATE_FAILED';
    case LanguageUpdateFailed = 'LANGUAGE_UPDATE_FAILED';
    case LanguageStorageFailed = 'LANGUAGE_STORAGE_FAILED';
    case LanguageErrorPolicyInvalid = 'LANGUAGE_ERROR_POLICY_INVALID';

    public function getValue(): string
    {
        return $this->value;
    }
}
