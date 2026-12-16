<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * A storage operation of this package failed locally: a statement failed or a read ended in error on a connection that
 * does not use `PDO::ERRMODE_EXCEPTION` (a `previous` is set only when actual `errorInfo` was available from the
 * driver — not on every non-exception-mode failure), a stored row cannot be read as a language record (required column
 * missing or invalid), an INSERT yielded no valid positive identity representable without loss as a PHP int (the INSERT
 * already ran; the identity may exist in the database), or a cursor close returned `false` after any successfully executed statement (no previous; for `create`, a close
 * failure prevents reading the new id). On a connection in `ERRMODE_EXCEPTION` the connection's own `PDOException`
 * propagates unchanged and is not wrapped here; in `ERRMODE_WARNING` an exception that a Host error handler throws
 * for the `E_WARNING` also propagates unchanged. Actual `maatify/php-persistence` execution failures during pagination and sort-order operations
 * propagate as the shared execution exception directly and are not wrapped here; local capacity, native PDO and Host
 * throwables are distinct from those shared failures. The local `getNextSortOrder` capacity guard raises this type (no
 * previous) when the next position would exceed the signed INT column range on 64-bit PHP; on 32-bit PHP, integer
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
