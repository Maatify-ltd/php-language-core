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
 * `PdoStatements::isDuplicateKey` (Unit, no database): only the MariaDB driver code 1062 is a duplicate key, whatever
 * the type the driver (or a test double) reports it in, and a failure without a readable driver error is never one.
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
            'float 1062' => [1062.0, true],
            'integer 1452 (foreign key)' => [1452, false],
            'integer 0' => [0, false],
            'numeric string of another code' => ['1452', false],
            'non-numeric string' => ['duplicate', false],
            'empty string' => ['', false],
            'null' => [null, false],
            'an array' => [[1062], false],
        ];
    }

    #[DataProvider('driverCodes')]
    public function test_a_thrown_driver_error_is_a_duplicate_key_only_for_code_1062(mixed $code, bool $expected): void
    {
        $failure = $this->driverError($code);

        self::assertSame($expected, PdoStatements::isDuplicateKey($failure));
    }

    #[DataProvider('driverCodes')]
    public function test_the_same_holds_for_the_driver_error_behind_a_storage_exception(mixed $code, bool $expected): void
    {
        $failure = LanguageStorageException::statementFailed('create', $this->driverError($code));

        self::assertSame($expected, PdoStatements::isDuplicateKey($failure));
    }

    public function test_a_failure_without_a_driver_error_is_not_a_duplicate_key(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKey(new RuntimeException('not a database error')));
        self::assertFalse(PdoStatements::isDuplicateKey(LanguageStorageException::statementFailed('create')));
    }

    public function test_a_driver_error_without_error_info_is_not_a_duplicate_key(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKey(new PDOException('no error info')));
    }

    private function driverError(mixed $code): PDOException
    {
        $error = new PDOException('driver error');
        $error->errorInfo = ['23000', $code, 'message'];

        return $error;
    }
}
