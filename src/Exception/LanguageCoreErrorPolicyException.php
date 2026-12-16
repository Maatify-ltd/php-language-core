<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * The LanguageCore policy refused a code/category pair: the code is not registered for that category in this package's
 * four-category map. This is a scoped refusal — categories outside the map pass without restriction — not a universal
 * enum or error-code validation. Raised by programming errors in this package or by an integrator-supplied error-code
 * override whose category does not match the exception class's own category. SYSTEM category, error code
 * `LANGUAGE_ERROR_POLICY_INVALID`.
 */
final class LanguageCoreErrorPolicyException extends LanguageCoreSystemException
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageErrorPolicyInvalid;
    }
}
