<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Repository\Pdo\PdoStatements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `PdoStatements::isDuplicateKeyRaw` (Unit, no database): only SQLSTATE 23000 with driver code 1062 (int or string) is
 * a duplicate key; a float, an alternative numeric string, a foreign-key code 1452, any other state, or a missing or
 * null field is never one.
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
    public function test_isDuplicateKeyRaw_checks_the_same_codes_on_a_raw_errorInfo_array(mixed $code, bool $expected): void
    {
        self::assertSame($expected, PdoStatements::isDuplicateKeyRaw(['23000', $code, 'message']));
    }

    public function test_isDuplicateKeyRaw_on_empty_or_missing_state_is_not_a_duplicate_key(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKeyRaw([]));
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['00000']));
    }

    public function test_isDuplicateKeyRaw_requires_the_exact_state_23000(): void
    {
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['42000', 1062, 'wrong state']));
        self::assertFalse(PdoStatements::isDuplicateKeyRaw([null, 1062, 'null state']));
    }


}
