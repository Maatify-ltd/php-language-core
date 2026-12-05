<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Exception\BusinessRule\BusinessRuleMaatifyException;
use Maatify\LanguageCore\Exception\LanguageCoreErrorPolicy;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Throwable;

/**
 * Business-rule failure of the package.
 */
abstract class LanguageCoreBusinessRuleException extends BusinessRuleMaatifyException implements LanguageCoreExceptionInterface
{
    /**
     * @param string $message the failure message
     * @param int $code an optional numeric code, passed to the parent unchanged
     * @param Throwable|null $previous the cause, if any
     * @param ErrorCodeInterface|null $errorCodeOverride replaces the error code the concrete class defines; the package policy still validates it against the category
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        ?ErrorCodeInterface $errorCodeOverride = null,
    ) {
        parent::__construct(
            message: $message,
            code: $code,
            previous: $previous,
            errorCodeOverride: $errorCodeOverride,
            policy: LanguageCoreErrorPolicy::instance(),
        );
    }
}
