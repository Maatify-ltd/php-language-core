<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * The LanguageCore error policy rejected a code/category pair: either a programming error in the package, or an
 * integrator-supplied error-code override whose category does not match the exception's own category. SYSTEM category,
 * error code `LANGUAGE_ERROR_POLICY_INVALID`.
 */
final class LanguageCoreErrorPolicyException extends LanguageCoreSystemException
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageErrorPolicyInvalid;
    }
}
