<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoStatements;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Isolated helper evidence: native driver fault induction for `closeCursor()` is impractical, so the helper that every
 * trusted-work and participating raw read now ends with is checked on its own. An unconfirmed close is a failure.
 */
final class PdoStatementsCursorCloseTest extends TestCase
{
    public function test_a_close_that_returns_false_is_raised_not_ignored(): void
    {
        $statement = new class extends PDOStatement {
            public function closeCursor(): bool
            {
                return false;
            }
        };

        $this->expectException(LanguageStorageException::class);

        PdoStatements::closeCursor($statement, 'language read cursor');
    }

    public function test_a_confirmed_close_returns_quietly(): void
    {
        $this->expectNotToPerformAssertions();

        $statement = new class extends PDOStatement {
            public function closeCursor(): bool
            {
                return true;
            }
        };

        PdoStatements::closeCursor($statement, 'language read cursor');

    }
}
