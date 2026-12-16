<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration\Support;

use Maatify\LanguageCore\Tests\Support\DisposableDatabaseGuard;
use PDO;
use Pdo\Mysql;
use RuntimeException;

/**
 * Opens the Integration connections, but only to a database proven disposable. `connect()` runs the disposability
 * guard; additional connections (including the information-schema connection) rely on `connect()` having run first.
 * The fixture schema connection allows multi-statements; workload connections do not. `installSchema()` requires
 * `connect()` to have already run on the same test. A connection is in `ERRMODE_EXCEPTION`, the recommended mode,
 * unless the test asks for another one: the package supports every PDO error mode.
 */
final class IntegrationDatabase
{
    /** The package database of the disposable instance, checked by the guard. */
    public static function connect(): PDO
    {
        $dsn = self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_DSN');
        $user = self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_USER');
        $pdo = self::open($dsn, $user);

        $databases = [];
        $statement = $pdo->query('SHOW DATABASES');
        if ($statement !== false) {
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $database) {
                if (is_string($database)) {
                    $databases[] = $database;
                }
            }
        }

        $token = getenv('LANGUAGE_CORE_INTEGRATION_RUN_TOKEN');
        DisposableDatabaseGuard::assertDisposable($dsn, $user, $token === false ? null : $token, $databases);

        return $pdo;
    }

    /** Checks the already guarded disposable connection without deleting any object. */
    public static function assertEmpty(PDO $pdo): void
    {
        $statement = $pdo->query('SHOW TABLES');
        if ($statement === false) {
            throw new RuntimeException('Residue check failed: SHOW TABLES failed.');
        }
        $tables = $statement->fetchAll(PDO::FETCH_COLUMN);
        if ($tables !== []) {
            throw new RuntimeException('Residue check failed: database is not empty: ' . json_encode($tables, JSON_THROW_ON_ERROR));
        }
    }

    /** Drops one owned fixture table; a zero affected-row count is successful. */
    public static function dropTable(PDO $pdo, string $table): void
    {
        if (!in_array($table, ['maa_language_core_language_settings', 'maa_language_core_languages'], true)) {
            throw new RuntimeException('Refusing to drop an unowned fixture table.');
        }
        if ($pdo->exec('DROP TABLE IF EXISTS `' . $table . '`') === false) {
            throw new RuntimeException('Fixture cleanup failed: ' . $table);
        }
    }

    /**
     * A second, independent connection to the same disposable database (concurrency and error-mode tests), in the given error mode. Call `connect()` first in
     * the same test so the guard has already vouched for the instance.
     */
    public static function another(int $errorMode = PDO::ERRMODE_EXCEPTION): PDO
    {
        return self::open(self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_USER'), $errorMode);
    }

    /** A connection to `information_schema` of the same disposable instance (no package tables visible; schema inspection), in the given error mode. */
    public static function informationSchema(int $errorMode = PDO::ERRMODE_EXCEPTION): PDO
    {
        $dsn = (string) preg_replace('/dbname=[^;]+/', 'dbname=information_schema', self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_DSN'));

        return self::open($dsn, self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_USER'), $errorMode);
    }

    /**
     * The first column of the first row of a query on the given connection via `fetchColumn`; `false` when no row
     * exists or when the fetch itself failed without throwing. A failed query is an error.
     */
    public static function scalar(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new RuntimeException('The query failed: ' . $sql);
        }

        return $statement->fetchColumn();
    }

    /** The result of a single-value query as an integer (a count, an id); anything else is an error. */
    public static function integer(PDO $pdo, string $sql): int
    {
        $value = self::scalar($pdo, $sql);
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new RuntimeException('The query did not return an integer: ' . $sql);
        }

        return (int) $value;
    }

    /**
     * Every row of a query as an associative array; a failed query is an error.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new RuntimeException('The query failed: ' . $sql);
        }

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('The query returned a row that is not an array: ' . $sql);
            }
            $named = [];
            foreach ($row as $column => $value) {
                $named[(string) $column] = $value;
            }
            $rows[] = $named;
        }

        return $rows;
    }

    /** A database value as an integer: accepts the native integer type or a decimal string matching `/^-?\d+$/` (not a roundtrip-validated integer string). */
    public static function toInt(mixed $value): int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            return (int) $value;
        }

        throw new RuntimeException('Not an integer value: ' . get_debug_type($value));
    }

    /** The driver error code of a PDOException (`errorInfo[1]`) when it is an int; `0` when errorInfo[1] is absent or not an int. */
    public static function driverCode(\PDOException $e): int
    {
        $code = $e->errorInfo[1] ?? null;

        return is_int($code) ? $code : 0;
    }

    /** The name of the package database (the schema the tables live in). */
    public static function databaseName(): string
    {
        return DisposableDatabaseGuard::DATABASE;
    }

    /**
     * Every Integration connection is a qualified Host connection (an exact native `PDO`, multi-statements disabled at
     * construction); only the schema installer, a fixture connection of its own, enables them.
     */
    private static function open(string $dsn, string $user, int $errorMode = PDO::ERRMODE_EXCEPTION, bool $multiStatements = false): PDO
    {
        return new PDO($dsn, $user, self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => $errorMode,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            Mysql::ATTR_MULTI_STATEMENTS => $multiStatements,
        ]);
    }

    /**
     * Applies the multi-statement schema file through a fixture connection of its own, after `connect()` vouched for the
     * disposable instance in the same test. The workload connections never enable multi-statements.
     */
    public static function installSchema(string $sql): void
    {
        $fixture = self::open(self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), self::requiredEnv('LANGUAGE_CORE_INTEGRATION_DB_USER'), PDO::ERRMODE_EXCEPTION, true);
        $fixture->exec($sql);
    }

    private static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException(
                $name . ' is not set. Run the Integration suite through `composer test:integration`.',
            );
        }

        return $value;
    }
}
