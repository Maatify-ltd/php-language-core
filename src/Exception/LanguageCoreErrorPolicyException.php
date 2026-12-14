<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * The LanguageCore error policy rejected a code/category pair that the package itself assembled; always a programming
 * error in the package, never an external input error. SYSTEM category, error code `LANGUAGE_ERROR_POLICY_INVALID`.
 */
final class LanguageCoreErrorPolicyException extends LanguageCoreSystemException
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageErrorPolicyInvalid;
    }
}
