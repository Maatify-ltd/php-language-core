<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use PDO;
use PDOStatement;

/**
 * Statement helpers shared by the PDO repositories: on a connection that does not throw, a statement that cannot be
 * prepared or run raises `LanguageStorageException` instead of being reported through a return value (on a connection
 * in `ERRMODE_EXCEPTION` the `PDOException` propagates), and an update reports whether a
 * target row matched.
 *
 * @internal
 */
final class PdoStatements
{
    private function __construct() {}

    public static function prepare(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->prepare($sql);

        if (!$statement instanceof PDOStatement) {
            throw LanguageStorageException::statementFailed('prepare', self::driverError($pdo->errorInfo()));
        }

        return $statement;
    }

    public static function query(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->query($sql);

        if (!$statement instanceof PDOStatement) {
            throw LanguageStorageException::statementFailed('query', self::driverError($pdo->errorInfo()));
        }

        return $statement;
    }

    /**
     * @param array<string, scalar|null> $parameters
     */
    public static function execute(PDOStatement $statement, array $parameters = []): void
    {
        if ($statement->execute($parameters) === false) {
            throw LanguageStorageException::statementFailed('execute', self::driverError($statement->errorInfo()));
        }
    }

    /**
     * Whether a failure is a MySQL/MariaDB duplicate-key error (driver code 1062), in either error mode: a thrown
     * `PDOException`, or the `LanguageStorageException` raised for a statement that failed silently, which carries the
     * driver's error as its previous exception. Any other failure, including a foreign-key error, is not a duplicate.
     */
    public static function isDuplicateKey(\Throwable $failure): bool
    {
        $driverError = self::driverErrorOf($failure);

        if ($driverError === null) {
            return false;
        }

        $code = $driverError->errorInfo[1] ?? null;

        return is_scalar($code) && (int) $code === 1062;
    }

    /**
     * The driver's error behind a failure: the `PDOException` itself, or the one a silent-mode `LanguageStorageException`
     * carries as its previous exception. Used to keep the cause when a failure is converted to a domain exception.
     */
    public static function driverErrorOf(\Throwable $failure): ?\PDOException
    {
        $driverError = $failure instanceof \PDOException ? $failure : $failure->getPrevious();

        return $driverError instanceof \PDOException ? $driverError : null;
    }

    /**
     * The driver's error of a failed statement as a `PDOException` (to travel as the previous exception), or `null`
     * when the driver reported none.
     *
     * @param array<array-key, mixed> $errorInfo
     */
    private static function driverError(array $errorInfo): ?\PDOException
    {
        if (!isset($errorInfo[0], $errorInfo[1]) || !is_string($errorInfo[0]) || !is_numeric($errorInfo[1])) {
            return null;
        }

        $exception = new \PDOException(sprintf('SQLSTATE[%s]: %s', $errorInfo[0], is_string($errorInfo[2] ?? null) ? $errorInfo[2] : 'driver error'));
        $exception->errorInfo = [$errorInfo[0], (int) $errorInfo[1], is_string($errorInfo[2] ?? null) ? $errorInfo[2] : null];

        return $exception;
    }

    /**
     * A stored integer column read exactly: an int, or a string in canonical integer form (no sign other than a
     * leading minus, no leading zeros, no decimals, no exponent, no spaces), at least `$minimum`.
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
     * Every remaining row of a result, whole: the registry has no declared maximum (DEC-009), so nothing is cut off or refused.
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
     * A stored `TINYINT(1)` flag as a bool. The column has no `CHECK`, so only 0 and 1 (as an int, a numeric string or a
     * bool) are accepted; any other value is a row that cannot be read.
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
     * Runs an update and reports whether a target row matched, including a row whose values did not change (MySQL
     * counts only changed rows). When no row changed, a locking read tells an unchanged target from a missing one.
     * The update and the locking read are current reads: they see the latest committed state, not the snapshot of a
     * `REPEATABLE READ` transaction, so a row that another transaction already deleted is reported as missing and a
     * row that exists stays locked until the surrounding transaction ends. When the id does not exist, `REPEATABLE READ` makes both the zero-row update and the locking read lock the gap around that id inside the caller's transaction, which blocks a concurrent insert into that gap (for an id above the current maximum, any new language) until the transaction ends; the locking read locks the same gap as the update, so it adds no reach (verified with two connections, `LanguageCoreMatchedTargetLocksIntegrationTest`). This happens only on the missing-target path, where the service raises `LanguageNotFoundException` and the Host's transaction is expected to end. `false` means no row matched.
     *
     * @param array<string, scalar|null> $parameters
     * @param array<string, scalar|null> $existsParameters
     */
    public static function update(
        PDO $pdo,
        string $sql,
        array $parameters,
        string $existsSql,
        array $existsParameters,
    ): bool {
        $statement = self::prepare($pdo, $sql);
        self::execute($statement, $parameters);

        if ($statement->rowCount() > 0) {
            return true;
        }

        $exists = self::prepare($pdo, $existsSql . ' FOR UPDATE');
        self::execute($exists, $existsParameters);

        $found = $exists->fetchColumn();

        if ($found === false) {
            self::assertNoReadError($exists);

            return false;
        }

        return true;
    }

    private static function assertNoReadError(PDOStatement $statement): void
    {
        $code = $statement->errorCode();

        if ($code !== null && $code !== '' && $code !== '00000') {
            throw LanguageStorageException::statementFailed('read (SQLSTATE ' . $code . ')');
        }
    }
}
