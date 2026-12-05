<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;
use UnexpectedValueException;

/** Consumer regression for #1244: native owned settlement and Host ownership under session CHAIN/RELEASE. */
final class PersistenceStableUpgradeIntegrationTest extends MariaDbTestCase
{
    /** @return iterable<string, array{int, int}> */
    public static function sessions(): iterable
    {
        foreach ([0, 1, 2] as $completion) {
            foreach ([PDO::ERRMODE_EXCEPTION, PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING] as $mode) {
                yield $completion . '-' . $mode => [$completion, $mode];
            }
        }
    }

    #[DataProvider('sessions')]
    public function test_owned_move_and_missing_target_leave_the_native_session_idle_and_usable(int $completion, int $mode): void
    {
        [$first, $second] = $this->fixture();
        $connection = IntegrationDatabase::another($mode);
        self::setCompletionType($connection, $completion);
        $repository = new PdoLanguageSettingsRepository($connection);

        try {
            self::assertTrue($repository->moveSortOrder($second, 1));
            self::assertFalse($connection->inTransaction());
            self::assertSame(1, IntegrationDatabase::integer($connection, 'SELECT 1'));
            self::assertSame([$second => 1, $first => 2], $this->sortPositions(), 'An independent connection observes the committed move.');
            self::assertFalse($repository->moveSortOrder(9999999, 1));
            self::assertFalse($connection->inTransaction());
            self::assertSame(1, IntegrationDatabase::integer($connection, 'SELECT 1'));
            self::assertSame($completion, self::completionType($connection));
            self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));
            self::assertTrue($repository->moveSortOrder($second, 2), 'A second operation owns a fresh transaction.');
            self::assertFalse($connection->inTransaction());
            self::assertSame([$first => 1, $second => 2], $this->sortPositions());
        } catch (Throwable $failure) {
            self::cleanupAfterFailure($connection);
            throw $failure;
        }

        self::resetSession($connection);
    }

    #[DataProvider('sessions')]
    public function test_a_host_transaction_remains_owned_by_the_host(int $completion, int $mode): void
    {
        [$first, $second] = $this->fixture();
        $connection = IntegrationDatabase::another($mode);
        self::setCompletionType($connection, $completion);

        try {
            self::assertTrue($connection->beginTransaction());
            self::assertSame(0, $connection->exec('SAVEPOINT host_before_move'));
            $repository = new PdoLanguageSettingsRepository($connection);
            self::assertTrue($repository->moveSortOrder($second, 1));
            self::assertTrue($connection->inTransaction());
            self::assertSame([$second => 1, $first => 2], self::positions($connection), 'The Host sees the actual move before rollback.');
            self::assertSame([$first => 1, $second => 2], $this->sortPositions(), 'The independent observer cannot see the uncommitted move.');

            self::assertFalse($repository->moveSortOrder(9999999, 1));
            self::assertTrue($connection->inTransaction());
            self::assertSame([$second => 1, $first => 2], self::positions($connection), 'An initial missing target preserves the Host writes.');
            self::assertSame(0, $connection->exec('RELEASE SAVEPOINT host_before_move'), 'The original Host savepoint still exists.');
            self::assertSame($completion, self::completionType($connection));
            self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));

            // The Host chooses its own end semantics; prevent its rollback from chaining or releasing the session.
            self::setCompletionType($connection, 0);
            self::assertTrue($connection->rollBack(), 'The Host rollback is acknowledged.');
            self::assertFalse($connection->inTransaction());
            self::assertSame([$first => 1, $second => 2], self::positions($connection));
            self::assertSame([$first => 1, $second => 2], $this->sortPositions(), 'Host rollback undoes the move.');
        } catch (Throwable $failure) {
            self::cleanupAfterFailure($connection);
            throw $failure;
        }

        self::resetSession($connection);
    }

    private static function setCompletionType(PDO $connection, int $completion): void
    {
        self::assertSame(0, $connection->exec('SET SESSION completion_type = ' . $completion));
        self::assertSame($completion, self::completionType($connection));
    }

    /** MySQL may return an integer while MariaDB may return the corresponding enum text. */
    private static function completionType(PDO $connection): int
    {
        return match (IntegrationDatabase::scalar($connection, 'SELECT @@SESSION.completion_type')) {
            0, '0', 'NO_CHAIN' => 0,
            1, '1', 'CHAIN' => 1,
            2, '2', 'RELEASE' => 2,
            default => throw new UnexpectedValueException('Unexpected completion_type value.'),
        };
    }

    /** @return array<int, int> */
    private static function positions(PDO $connection): array
    {
        $positions = [];
        foreach (IntegrationDatabase::rows($connection, 'SELECT language_id, sort_order FROM maa_language_core_language_settings ORDER BY sort_order, language_id') as $row) {
            $positions[IntegrationDatabase::toInt($row['language_id'])] = IntegrationDatabase::toInt($row['sort_order']);
        }

        return $positions;
    }

    private static function resetSession(PDO $connection): void
    {
        self::setCompletionType($connection, 0);
        if ($connection->inTransaction()) {
            self::assertTrue($connection->rollBack());
        }
        self::assertFalse($connection->inTransaction());
    }

    /** Cleanup must not replace the assertion or driver failure that led here. */
    private static function cleanupAfterFailure(PDO $connection): void
    {
        try {
            self::resetSession($connection);
        } catch (Throwable) {
            // Preserve the original failure, including when a lost session prevents cleanup.
        }
    }

    /** @return array{int, int} */
    private function fixture(): array
    {
        $first = $this->addLanguage('First', 'qa');
        $second = $this->addLanguage('Second', 'qb');
        $this->addSettings($first, sortOrder: 1);
        $this->addSettings($second, sortOrder: 2);

        return [$first, $second];
    }
}
