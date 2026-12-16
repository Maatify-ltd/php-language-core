<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsEscalationPolicy;

/**
 * A language code is already taken. Raised by `createLanguage` and `updateLanguageCode` when the service precheck
 * detects the conflict (before SQL; `$previous` is `null`), and by the repository's `create` and `updateCode` when the
 * unique key rejects a duplicate — the repository verifies the driver code is `1062` and the SQLSTATE is `23000` on
 * the actual first shared/native failure, then passes the original driver error as `$previous`. CONFLICT category,
 * error code `LANGUAGE_ALREADY_EXISTS`, HTTP 409 — the severity is independent of whether `$previous` is set.
 */
final class LanguageAlreadyExistsException extends LanguageCoreConflictException
{
    /**
     * @param string $code the code that is taken, as supplied
     * @param \Throwable|null $previous the original driver error when the repository verified a unique-key violation;
     *                                  `null` when the service's own precheck raised this exception before any SQL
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
