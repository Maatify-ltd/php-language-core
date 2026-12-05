<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * The next sort position cannot fit the signed INT column (no previous exception on 64-bit PHP; the persistence
 * execution exception is preserved when PHP integer exhaustion is detected first on 32-bit PHP), or
 * a storage operation of the package failed without the connection raising its own error: a statement failed or a read
 * ended with an error on a connection that does not use `PDO::ERRMODE_EXCEPTION` (a failed `prepare`, `query` or
 * `execute` carries the driver's error as its previous exception,
 * except `searchPage`, whose previous exception is the paginator's `PaginationExecutionException`, which carries no driver error), a stored row cannot be read as a language (a required
 * column is missing or invalid), an insert yielded no valid positive identity representable without loss as a PHP int (the identity may already exist), or a sort-order operation failed on a connection that does
 * not throw (its previous exception is the `maatify/php-persistence` execution exception, which carries no driver error). On a connection in `ERRMODE_EXCEPTION` the connection's own `PDOException` propagates unchanged and is not
 * wrapped in this type, and in `ERRMODE_WARNING` an exception that a Host error handler throws for the `E_WARNING` is not wrapped either. The fallback lock path raises it too when `GET_LOCK`/`RELEASE_LOCK` is not the scalar `1` or `'1'` or a fallback cursor close returns `false` (no previous exception in those cases); a query or fetch that throws still propagates its own throwable. Exact table: the Package Reference, Failure Handling.
 */
final class LanguageStorageException extends LanguageCoreSystemException
{
    /**
     * @param \Throwable|null $driverError the driver's error of the statement (a `PDOException` built from its error
     *                                     info), kept as the previous exception when the driver reported one; `searchPage`
     *                                     passes the paginator's `PaginationExecutionException` instead (the paginator does not expose the driver error)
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
