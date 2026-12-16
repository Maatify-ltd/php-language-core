<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsEscalationPolicy;

/**
 * A language code is already taken. Raised by `createLanguage` and `updateLanguageCode` when the service's precheck
 * detects the conflict before the write (`$previous` is `null`; the service queries the registry before writing), and
 * by the repository's `create` and `updateCode` when a unique-key violation is verified:
 * — INSERT thrown-path (exception mode): the native `PDOException` for SQLSTATE `23000` / driver code `1062` (int or
 *   string), confirmed by fresh statement `errorInfo`; `$previous` is that native exception.
 * — INSERT false-return-path (non-exception mode): a diagnostic `PDOException` constructed from the fresh statement
 *   `errorInfo` (not a prior thrown exception); `$previous` is that diagnostic.
 * — Matched UPDATE: the persistence evidence verifies duplicate-key failure of the intended UPDATE execute; `$previous`
 *   is the exact first shared/native throwable (not a fabricated driver exception).
 * CONFLICT category, error code `LANGUAGE_ALREADY_EXISTS`, HTTP 409 — the severity is independent of `$previous`.
 */
final class LanguageAlreadyExistsException extends LanguageCoreConflictException
{
    /**
     * @param string $code the code that is taken, as supplied
     * @param \Throwable|null $previous the exact native exception or shared/native throwable on the thrown-path, the
     *                                  diagnostic PDO previous on the false-return path; `null` when the service's
     *                                  own precheck raised this exception before the write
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
