<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\EscalationPolicyInterface;
use Maatify\Exceptions\Exception\Conflict\GenericConflictMaatifyException;
use Maatify\LanguageCore\Exception\LanguageCoreErrorPolicy;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Throwable;

/**
 * Conflict failure of the package.
 */
abstract class LanguageCoreConflictException extends GenericConflictMaatifyException implements LanguageCoreExceptionInterface
{
    /**
     * @param string $message the failure message
     * @param int $code an optional numeric code, passed to the parent unchanged
     * @param Throwable|null $previous the cause, if any
     * @param ErrorCodeInterface|null $errorCodeOverride replaces the error code the concrete class defines; the package policy still validates it against the category
     * @param EscalationPolicyInterface|null $escalationPolicy overrides the default escalation; concrete subclasses that must keep their own category regardless of the previous exception's severity supply a noop here
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        ?ErrorCodeInterface $errorCodeOverride = null,
        ?EscalationPolicyInterface $escalationPolicy = null,
    ) {
        parent::__construct(
            message: $message,
            code: $code,
            previous: $previous,
            errorCodeOverride: $errorCodeOverride,
            policy: LanguageCoreErrorPolicy::instance(),
            escalationPolicy: $escalationPolicy,
        );
    }
}
