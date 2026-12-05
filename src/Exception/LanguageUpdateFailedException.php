<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * Settings could not be written: settings upsert was reported as `false` by a repository implementation.
 * The service has no separate sort-position write after upsert; sort moves report a missing target as not-found. A name or code the caller got wrong is not this failure: it is a
 * `LanguageCoreInvalidArgumentException`, raised before any write. System category, error code `LANGUAGE_UPDATE_FAILED`.
 */
final class LanguageUpdateFailedException extends LanguageCoreSystemException
{
    /**
     * @param string $operation what was being changed (`settings` in the service; other labels remain valid for a Host's own use), as shown in the message
     */
    public function __construct(string $operation)
    {
        parent::__construct(
            sprintf('Failed to update language (%s).', $operation),
        );
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageUpdateFailed;
    }
}
