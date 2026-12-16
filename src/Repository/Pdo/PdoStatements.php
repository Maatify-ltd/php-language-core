<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use PDO;
use PDOStatement;

/**
 * Statement helpers shared by the PDO repositories: on a connection that does not throw, a statement that cannot be
 * prepared or run raises `LanguageStorageException` instead of being reported through a return value (on a connection
 * in `ERRMODE_EXCEPTION` the `PDOException` propagates).
 *
 * @internal
 */
final class PdoStatements
{
    private function __construct() {}

    /**
     * Wraps `PDO::prepare`. On a connection in `ERRMODE_EXCEPTION` a failure propagates as the connection's own
     * `PDOException`; in non-exception modes a `false` return raises `LanguageStorageException` with a diagnostic
     * previous from `PDO::errorInfo`.
     */
    public static function prepare(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->prepare($sql);

        if (!$statement instanceof PDOStatement) {
            throw LanguageStorageException::statementFailed('prepare', self::driverError($pdo->errorInfo()));
        }

        return $statement;
    }

    /**
     * Wraps `PDO::query` for parameter-free SQL. On a connection in `ERRMODE_EXCEPTION` a failure propagates as the
     * connection's own `PDOException`; in non-exception modes a `false` return raises `LanguageStorageException` with
     * a diagnostic previous from `PDO::errorInfo`.
     */
    public static function query(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->query($sql);

        if (!$statement instanceof PDOStatement) {
            throw LanguageStorageException::statementFailed('query', self::driverError($pdo->errorInfo()));
        }

        return $statement;
    }

    /**
     * Executes the statement and raises `LanguageStorageException` on a false return; a thrown `PDOException` or Host
     * warning handler throwable propagates unchanged (the caller decides its classification). Does not classify
     * duplicate-key failures; callers that need that classification handle the false return themselves.
     *
     * @param array<string, scalar|null> $parameters
     */
    public static function execute(PDOStatement $statement, array $parameters = []): void
    {
        if ($statement->execute($parameters) === false) {
            throw LanguageStorageException::statementFailed('execute', self::driverError($statement->errorInfo()));
        }
    }

    /**
     * Whether a raw `errorInfo` array from `PDOStatement::errorInfo()` or `PDO::errorInfo()` describes a MySQL/MariaDB
     * duplicate-key (SQLSTATE 23000, driver code 1062 as int or string). Foreign-key errors share the same SQLSTATE
     * but use driver code 1452, so the driver code must be checked strictly.
     *
     * @param array<array-key, mixed> $errorInfo
     */
    public static function isDuplicateKeyRaw(array $errorInfo): bool
    {
        return ($errorInfo[0] ?? null) === '23000'
            && (($errorInfo[1] ?? null) === 1062 || ($errorInfo[1] ?? null) === '1062');
    }

    /**
     * A diagnostic `PDOException` built from usable `errorInfo` (a string SQLSTATE and a numeric driver code) to
     * travel as the previous exception; `null` when the driver reports no usable pair. The constructed exception
     * carries the SQLSTATE and driver code from the array — it was not thrown by the driver and is a diagnostic
     * carrier only. Used by callers that read `errorInfo` directly (the false-return path in silent and warning modes).
     *
     * @param array<array-key, mixed> $errorInfo
     */
    public static function driverError(array $errorInfo): ?\PDOException
    {
        if (!isset($errorInfo[0], $errorInfo[1]) || !is_string($errorInfo[0]) || !is_numeric($errorInfo[1])) {
            return null;
        }

        $exception = new \PDOException(sprintf('SQLSTATE[%s]: %s', $errorInfo[0], is_string($errorInfo[2] ?? null) ? $errorInfo[2] : 'driver error'));
        $exception->errorInfo = [$errorInfo[0], (int) $errorInfo[1], is_string($errorInfo[2] ?? null) ? $errorInfo[2] : null];

        return $exception;
    }

    /**
     * A stored integer column read exactly: a PHP `int`, or a decimal string in canonical form (optional leading
     * minus, no leading zeros, no decimal point, no exponent, no spaces) whose integer roundtrip (`(string)(int)`)
     * matches, at least `$minimum`. Raises `LanguageStorageException` when the value is not representable or is below
     * `$minimum`.
     *
     * @throws LanguageStorageException
     */
    public static function integer(mixed $value, string $table, int $minimum = PHP_INT_MIN): int
    {
        if (is_string($value) && preg_match('/^-?(0|[1-9][0-9]*)$/', $value) === 1 && (string) (int) $value === $value) {
            $value = (int) $value;
        }

        if (!is_int($value) || $value < $minimum) {
            throw LanguageStorageException::unreadableRow($table);
        }

        return $value;
    }

    /**
     * A stored nullable string column: `null` or a string, exactly as stored (an empty string stays an empty string).
     *
     * @throws LanguageStorageException
     */
    public static function nullableString(mixed $value, string $table): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw LanguageStorageException::unreadableRow($table);
        }

        return $value;
    }

    /**
     * Next row of a result as an associative array, or `null` at the normal end of the result. `fetch()` also returns
     * `false` when the read itself failed on a connection that is not in exception mode, so an end that comes with an
     * error code raises `LanguageStorageException` instead of looking like the end of the results.
     *
     * @return array<string, mixed>|null
     */
    public static function fetchRow(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            /** @var array<string, mixed> $row */
            return $row;
        }

        self::assertNoReadError($statement);

        return null;
    }

    /**
     * Every remaining row of a result, whole: the registry has no declared maximum, so nothing is cut off or refused.
     *
     * @return list<array<string, mixed>>
     * @throws LanguageStorageException
     */
    public static function allRows(PDOStatement $statement): array
    {
        $rows = [];

        while (($row = self::fetchRow($statement)) !== null) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * A stored `TINYINT(1)` flag as a bool: accepts exactly `true`, `1` (int), or `'1'` (string) for `true`, and
     * `false`, `0` (int), or `'0'` (string) for `false`. Any other value raises `LanguageStorageException`.
     *
     * @throws LanguageStorageException
     */
    public static function flag(mixed $value, string $table): bool
    {
        if ($value === true || $value === 1 || $value === '1') {
            return true;
        }

        if ($value === false || $value === 0 || $value === '0') {
            return false;
        }

        throw LanguageStorageException::unreadableRow($table);
    }

    /**
     * Confirms the end of a statement's cursor: a `closeCursor()` that returns `false` is a failure, never a result. Trusted
     * `hostWork` and every participating raw operation must leave no open cursor and must raise a failed close.
     *
     * @throws LanguageStorageException
     */
    public static function closeCursor(PDOStatement $statement, string $operation): void
    {
        if ($statement->closeCursor() === false) {
            throw LanguageStorageException::statementFailed($operation);
        }
    }

    private static function assertNoReadError(PDOStatement $statement): void
    {
        $code = $statement->errorCode();

        if ($code !== null && $code !== '' && $code !== '00000') {
            throw LanguageStorageException::statementFailed('read (SQLSTATE ' . $code . ')');
        }
    }
}
