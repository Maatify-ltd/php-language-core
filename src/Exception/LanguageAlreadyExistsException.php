<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsEscalationPolicy;

/**
 * A language code is already taken: raised by `createLanguage` and `updateLanguageCode` when another language owns the
 * code, and by the repository's `create` and `updateCode` when the unique key rejects a duplicate (driver code 1062).
 * Conflict category, error code `LANGUAGE_ALREADY_EXISTS`.
 */
final class LanguageAlreadyExistsException extends LanguageCoreConflictException
{
    /**
     * @param string $code the code that is taken, as supplied
     * @param \Throwable|null $previous the driver error when the unique key raised it, `null` when the service's own check did
     */
    public function __construct(string $code, ?\Throwable $previous = null)
    {
        parent::__construct(
            sprintf('Language with code "%s" already exists.', $code),
            0,
            $previous,
            escalationPolicy: LanguageAlreadyExistsEscalationPolicy::instance(),
        );
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageAlreadyExists;
    }
}
