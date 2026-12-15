<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;

/**
 * A storage operation of the package failed without the connection raising its own error: a statement failed or a read
 * ended with an error on a connection that does not use `PDO::ERRMODE_EXCEPTION` (a failed `prepare`, `query` or
 * `execute` carries the driver's error as its previous exception), a stored row cannot be read as a language (a
 * required column is missing or invalid), or an insert yielded no valid positive identity representable without loss as
 * a PHP int (the INSERT already ran, so the identity may exist in the database). On a connection in `ERRMODE_EXCEPTION`
 * the connection's own `PDOException` propagates unchanged and is not wrapped in this type, and in `ERRMODE_WARNING`
 * an exception that a Host error handler throws for the `E_WARNING` is not wrapped either. The local `getNextSortOrder`
 * capacity guard raises this type (no previous exception) when the next position would exceed the signed INT column
 * range on 64-bit PHP; on 32-bit PHP, PHP integer exhaustion inside the shared engine raises `OrderingExecutionException`
 * before the local guard fires. Actual `maatify/php-persistence` execution failures during pagination and sort-order operations
 * propagate as the shared execution exception directly (not wrapped here); local capacity, native PDO and Host throwables are distinct. The fallback lock path raises it too when `GET_LOCK`/`RELEASE_LOCK` is not
 * the scalar `1` or `'1'` or a fallback cursor close returns `false` (no previous exception in those cases); a query
 * or fetch that throws still propagates its own throwable. Exact table: the Package Reference, Failure Handling.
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
