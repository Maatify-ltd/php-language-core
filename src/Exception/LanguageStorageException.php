<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * A storage operation of this package failed locally. An ordinary prepare, query or execute that reports failure
 * without throwing raises this type with a diagnostic PDO previous only when usable `errorInfo` is available from the
 * driver (verified INSERT duplicates are classified as `LanguageAlreadyExistsException` instead). A fetch that ends
 * with an error SQLSTATE, a required cursor close returning `false`, or an unreadable stored row raises it without an
 * invented previous. A successful INSERT followed by a failed cursor close never reads the id; an invalid or
 * unrepresentable `lastInsertId` also raises it after INSERT; neither failure proves absence of the identity in the
 * database. Native PDO or Host throwables are not wrapped here. Actual `maatify/php-persistence` execution failures during pagination and sort-order operations
 * propagate as the shared execution exception directly and are not wrapped here;
 * local capacity, native PDO and Host throwables are distinct from those shared failures. Ordinary close guard applies
 * to paths that explicitly check it, not every reader. The local `getNextSortOrder` capacity guard raises this type
 * (no previous) when the next position would exceed the signed INT column range on 64-bit PHP; on 32-bit PHP, integer
 * exhaustion inside the shared engine raises `OrderingExecutionException` before the local guard fires. The fallback
 * lock path raises this type when `GET_LOCK`/`RELEASE_LOCK` does not return the scalar `1` or `'1'`, or a fallback
 * cursor close returns `false` (no previous in those cases); a query or fetch that throws still propagates its own
 * throwable. Exact failure table: the Package Reference, Failure Handling.
 */
final class LanguageStorageException extends LanguageCoreSystemException
{
    /**
     * @param \Throwable|null $driverError the driver's error of the statement (a `PDOException` built from its error
     *                                     info), kept as the previous exception when the driver reported one
     */
    public static function statementFailed(string $operation, ?\Throwable $driverError = null): self
    {
        return new self(sprintf('Language storage operation failed (%s).', $operation), 0, $driverError);
    }

    public static function unreadableRow(string $table): self
    {
        return new self(sprintf('A stored row of "%s" cannot be read as a language record.', $table));
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return LanguageCoreErrorCodeEnum::LanguageStorageFailed;
    }
}
