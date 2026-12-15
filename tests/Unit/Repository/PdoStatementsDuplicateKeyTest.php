<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoStatements;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * `PdoStatements::isDuplicateKey` and `isDuplicateKeyRaw` (Unit, no database): only the MariaDB driver code 1062 is a
 * duplicate key (integer or string), and a float, a foreign-key code, or a failure that is not a PDOException is never
 * one. `isDuplicateKey` does not look through previous exceptions.
 */
final class PdoStatementsDuplicateKeyTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool}> the `errorInfo[1]` value and whether it is a duplicate key
     */
    public static function driverCodes(): array
    {
        return [
            'integer 1062' => [1062, true],
            'numeric string 1062' => ['1062', true],
            'float 1062' => [1062.0, false],
            'integer 1452 (foreign key)' => [1452, false],
            'integer 0' => [0, false],
            'numeric string of another code' => ['1452', false],
            'non-numeric string' => ['duplicate', false],
            'empty string' => ['', false],
            'null' => [null, false],
            'an array' => [[1062], false],
            'non-canonical float string 1062.0' => ['1062.0', false],
            'scientific notation 1.062e3' => ['1.062e3', false],
            'float with fraction 1062.9' => [1062.9, false],
        ];
    }

    #[DataProvider('driverCodes')]
    public function test_a_thrown_driver_error_is_a_duplicate_key_only_for_code_1062(mixed $code, bool $expected): void
    {
        $failure = $this->driverError($code);

        self::assertSame($expected, PdoStatements::isDuplicateKey($failure));
    }

    #[DataProvider('driverCodes')]
    public function test_isDuplicateKeyRaw_checks_the_same_codes_on_a_raw_errorInfo_array(mixed $code, bool $expected): void
    {
        self::assertSame($expected, PdoStatements::isDuplicateKeyRaw(['23000', $code, 'message']));
    }

    public function test_a_failure_without_a_driver_error_is_not_a_duplicate_key(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKey(new RuntimeException('not a database error')));
        self::assertFalse(PdoStatements::isDuplicateKey(LanguageStorageException::statementFailed('create')));
    }

    public function test_isDuplicateKey_does_not_look_through_previous_exceptions(): void
    {
        // isDuplicateKey only inspects the exception itself, not its previous: a handler may throw a PDOException with
        // a 23000/1062 pair wrapping a FK error, and that must not be misclassified as a duplicate key.
        $driver = $this->driverError(1062);
        $wrapper = LanguageStorageException::statementFailed('create', $driver);

        self::assertTrue(PdoStatements::isDuplicateKey($driver), 'the PDOException itself is a duplicate key');
        self::assertFalse(PdoStatements::isDuplicateKey($wrapper), 'a wrapper that is not a PDOException is never a duplicate key, even with a 1062 previous');
    }

    public function test_a_driver_error_without_error_info_is_not_a_duplicate_key(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKey(new PDOException('no error info')));
        self::assertFalse(PdoStatements::isDuplicateKeyRaw([]));
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['00000']));
    }

    public function test_isDuplicateKeyRaw_requires_the_exact_state_23000(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['42000', 1062, 'wrong state']));
        self::assertFalse(PdoStatements::isDuplicateKeyRaw([null, 1062, 'null state']));
    }

    private function driverError(mixed $code): PDOException
    {
        $error = new PDOException('driver error');
        $error->errorInfo = ['23000', $code, 'message'];

        return $error;
    }
}
