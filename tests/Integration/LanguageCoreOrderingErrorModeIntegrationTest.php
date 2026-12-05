<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use ErrorException;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * The sort-order operations (`getNextSortOrder`, `moveSortOrder`) and `createLanguage` through the service in every PDO error mode (H11). `maatify/php-persistence`
 * rc.2 checks every statement of its Ordering operations and raises its own execution exception where a connection
 * that does not throw reports a failure through a return value, so the package no longer refuses such a connection.
 * Failures are real here (another connection holds a write lock, or a check constraint rejects one statement after another
 * statement of the same move already ran), never mocked.
 *
 * In `ERRMODE_EXCEPTION` the connection's `PDOException` reaches the caller unchanged; in `ERRMODE_SILENT` and
 * `ERRMODE_WARNING` the caller gets `LanguageStorageException` whose previous exception is the library's execution
 * exception (no driver error is invented: the library does not expose one).
 */
final class LanguageCoreOrderingErrorModeIntegrationTest extends MariaDbTestCase
{
    private const FIRST_ID = 9501;
    private const SECOND_ID = 9502;
    private const THIRD_ID = 9503;
    private const CREATED_CODE = 'zxn';
    private const CONSTRAINT = 'maa_language_core_h11_reject';
    /** The target update of the move below writes this position: the check constraint rejects it after the shift ran. */
    private const REJECTED_POSITION = 900001;

    private PDO $setup;
    private ?PDO $locker = null;
    private ?PDO $transactional = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setup = $this->pdo;
        $this->removeFixture();
        $this->setup->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . self::FIRST_ID . ", 'ZX Order A', 'zxo', 1), (" . self::SECOND_ID . ", 'ZX Order B', 'zxp', 1), (" . self::THIRD_ID . ", 'ZX Order C', 'zxq', 1)");
        $this->setup->exec('INSERT INTO maa_language_core_language_settings (language_id, direction, sort_order) VALUES (' . self::FIRST_ID . ", 'ltr', 900001), (" . self::SECOND_ID . ", 'ltr', 900002), (" . self::THIRD_ID . ", 'ltr', 900003)");
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        $this->releaseTableLock();
        if ($this->transactional?->inTransaction() === true) {
            $this->transactional->rollBack();
        }
        if (isset($this->setup)) {
            $this->dropRejection();
            $this->removeFixture();
        }

        parent::tearDown();
    }

    /** @return array<string, array{int}> */
    public static function modes(): array
    {
        return [
            'exception' => [PDO::ERRMODE_EXCEPTION],
            'silent' => [PDO::ERRMODE_SILENT],
            'warning' => [PDO::ERRMODE_WARNING],
        ];
    }

    #[DataProvider('modes')]
    public function test_both_operations_succeed_and_leave_the_error_mode_alone(int $mode): void
    {
        $connection = $this->connection($mode);
        $repository = new PdoLanguageSettingsRepository($connection);

        self::assertSame(900004, $repository->getNextSortOrder());
        self::assertTrue($repository->moveSortOrder(self::THIRD_ID, 900001));
        self::assertSame([self::FIRST_ID => 900002, self::SECOND_ID => 900003, self::THIRD_ID => 900001], $this->positions());
        self::assertFalse($repository->moveSortOrder(9999999, 1), 'A language without a settings row is reported as not matched, not as a failure.');
        self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));
        self::assertFalse($connection->inTransaction());
    }

    #[DataProvider('modes')]
    public function test_a_failing_next_position_read_raises_and_never_reports_one(int $mode): void
    {
        $repository = new PdoLanguageSettingsRepository($this->connectionWithTableLocked($mode));

        $failure = $this->failureOf(static fn(): int => $repository->getNextSortOrder(), $mode);

        $this->assertFailureForMode($failure, $mode);
    }

    #[DataProvider('modes')]
    public function test_a_move_whose_statements_fail_raises_and_changes_nothing(int $mode): void
    {
        $repository = new PdoLanguageSettingsRepository($this->connectionWithTableLocked($mode));

        $failure = $this->failureOf(static fn(): bool => $repository->moveSortOrder(self::THIRD_ID, 900001), $mode);

        $this->assertFailureForMode($failure, $mode);
        $this->releaseTableLock();
        self::assertSame([self::FIRST_ID => 900001, self::SECOND_ID => 900002, self::THIRD_ID => 900003], $this->positions());
    }

    #[DataProvider('modes')]
    public function test_a_move_that_fails_after_its_shift_ran_is_rolled_back_whole(int $mode): void
    {
        $this->rejectPosition();
        $connection = $this->connection($mode);
        $repository = new PdoLanguageSettingsRepository($connection);

        $failure = $this->failureOf(static fn(): bool => $repository->moveSortOrder(self::THIRD_ID, 900001), $mode);

        $this->assertFailureForMode($failure, $mode);
        self::assertSame([self::FIRST_ID => 900001, self::SECOND_ID => 900002, self::THIRD_ID => 900003], $this->positions(), 'The shift of the first statement is undone.');
        self::assertFalse($connection->inTransaction(), 'The transaction the move opened is closed.');
        self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));
    }

    #[DataProvider('modes')]
    public function test_a_caller_owned_transaction_survives_a_failed_move_with_only_the_move_undone(int $mode): void
    {
        $this->rejectPosition();
        $connection = $this->connection($mode);
        $repository = new PdoLanguageSettingsRepository($connection);
        $this->transactional = $connection;
        $connection->beginTransaction();
        $connection->exec("UPDATE maa_language_core_languages SET name = 'ZX Kept' WHERE id = " . self::FIRST_ID);

        $failure = $this->failureOf(static fn(): bool => $repository->moveSortOrder(self::THIRD_ID, 900001), $mode);

        $this->assertFailureForMode($failure, $mode);
        self::assertTrue($connection->inTransaction(), 'The caller still owns its transaction.');
        self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));
        self::assertSame([self::FIRST_ID => 900001, self::SECOND_ID => 900002, self::THIRD_ID => 900003], $this->positionsThrough($connection), 'The move is undone inside the caller\'s transaction.');
        self::assertSame('ZX Kept', IntegrationDatabase::scalar($connection, 'SELECT name FROM maa_language_core_languages WHERE id = ' . self::FIRST_ID), 'The caller\'s earlier work is kept.');
        $connection->rollBack();
        self::assertSame('ZX Order A', IntegrationDatabase::scalar($this->setup, 'SELECT name FROM maa_language_core_languages WHERE id = ' . self::FIRST_ID));
    }

    #[DataProvider('modes')]
    public function test_create_language_through_the_service_succeeds_in_every_mode(int $mode): void
    {
        $connection = $this->connection($mode);

        $id = $this->service($connection)->createLanguage($this->createCommand());

        self::assertGreaterThan(0, $id);
        self::assertSame(900004, IntegrationDatabase::integer($this->setup, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id), 'The new language is appended after the last position.');
        self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));
        self::assertFalse($connection->inTransaction());
    }

    #[DataProvider('modes')]
    public function test_create_language_whose_next_position_read_fails_raises_and_writes_nothing(int $mode): void
    {
        $connection = $this->connectionWithTableLocked($mode);

        $failure = $this->failureOf(fn(): int => $this->service($connection)->createLanguage($this->createCommand()), $mode);

        $this->assertFailureForMode($failure, $mode);
        $this->releaseTableLock();
        self::assertSame(0, IntegrationDatabase::integer($this->setup, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = '" . self::CREATED_CODE . "'"), 'The failing read comes before the INSERT: no identity row exists.');
        self::assertSame($mode, $connection->getAttribute(PDO::ATTR_ERRMODE));
        self::assertFalse($connection->inTransaction());
    }

    public function test_a_host_error_handler_that_throws_on_warnings_surfaces_its_own_exception_and_leaves_the_data_alone(): void
    {
        $connection = $this->connectionWithTableLocked(PDO::ERRMODE_WARNING);
        $repository = new PdoLanguageSettingsRepository($connection);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $reads = $this->throwableOf(static fn(): int => $repository->getNextSortOrder());
            $moves = $this->throwableOf(static fn(): bool => $repository->moveSortOrder(self::THIRD_ID, 900001));
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(ErrorException::class, $reads, 'The Host\'s own handler decides: its exception reaches the caller, the package does not wrap it.');
        self::assertInstanceOf(ErrorException::class, $moves);
        self::assertFalse($connection->inTransaction(), 'The transaction the move opened is closed.');
        $this->releaseTableLock();
        self::assertSame([self::FIRST_ID => 900001, self::SECOND_ID => 900002, self::THIRD_ID => 900003], $this->positions());
    }

    private function throwableOf(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The operation reported success although its statements failed.');
    }

    private function service(PDO $connection): LanguageManagementService
    {
        return new LanguageManagementService(new PdoLanguageRepository($connection), new PdoLanguageSettingsRepository($connection));
    }

    private function createCommand(): CreateLanguageCommand
    {
        return new CreateLanguageCommand('ZX Created', self::CREATED_CODE, TextDirectionEnum::Ltr, null);
    }

    /** The failure the callable raises on the given connection, with PHP warnings of `ERRMODE_WARNING` not turning into test errors. */
    private function failureOf(callable $operation, int $mode): Throwable
    {
        $previousHandler = set_error_handler(static fn(): bool => $mode === PDO::ERRMODE_WARNING);

        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            restore_error_handler();
            unset($previousHandler);
        }

        self::fail('The operation reported success although its statements failed.');
    }

    private function assertFailureForMode(Throwable $failure, int $mode): void
    {
        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $failure, 'The connection\'s own exception reaches the caller unchanged.');

            return;
        }

        self::assertInstanceOf(LanguageStorageException::class, $failure);
        self::assertNotInstanceOf(PDOException::class, $failure->getPrevious(), 'No driver error is invented: the library does not expose one.');
        self::assertNotNull($failure->getPrevious(), 'The cause the library reported is kept.');
        self::assertStringContainsString('Ordering', $failure->getPrevious()::class);
    }

    private function connectionWithTableLocked(int $mode): PDO
    {
        $this->locker = $this->connection(PDO::ERRMODE_EXCEPTION);
        $this->locker->exec('LOCK TABLES maa_language_core_language_settings WRITE');
        $connection = $this->connection($mode);
        $connection->exec('SET SESSION lock_wait_timeout = 1');

        return $connection;
    }

    /** Release the table lock on the owning connection, including teardown after a failed assertion. */
    private function releaseTableLock(): void
    {
        $this->locker?->exec('UNLOCK TABLES');
        $this->locker = null;
    }

    /** A check constraint that rejects the one update of the move that writes the first position, after the shift already ran. */
    private function rejectPosition(): void
    {
        $this->dropRejection();
        $this->setup->exec(
            'ALTER TABLE maa_language_core_language_settings ADD CONSTRAINT ' . self::CONSTRAINT
            . ' CHECK (NOT (language_id = ' . self::THIRD_ID . ' AND sort_order = ' . self::REJECTED_POSITION . '))',
        );
    }

    private function dropRejection(): void
    {
        $exists = IntegrationDatabase::integer(
            $this->setup,
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'maa_language_core_language_settings' AND CONSTRAINT_NAME = '" . self::CONSTRAINT . "'",
        );

        if ($exists > 0) {
            $this->setup->exec('ALTER TABLE maa_language_core_language_settings DROP CONSTRAINT ' . self::CONSTRAINT);
        }
    }

    /** @return array<int, int> */
    private function positions(): array
    {
        return $this->positionsThrough($this->setup);
    }

    /** @return array<int, int> */
    private function positionsThrough(PDO $connection): array
    {
        $byId = [];
        foreach ([self::FIRST_ID, self::SECOND_ID, self::THIRD_ID] as $id) {
            $byId[$id] = IntegrationDatabase::integer($connection, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id);
        }
        ksort($byId);

        return $byId;
    }

    private function connection(int $mode): PDO
    {
        return IntegrationDatabase::another($mode);
    }

    private function removeFixture(): void
    {
        $this->setup->exec("DELETE FROM maa_language_core_language_settings WHERE language_id IN (SELECT id FROM maa_language_core_languages WHERE code = '" . self::CREATED_CODE . "')");
        $this->setup->exec("DELETE FROM maa_language_core_languages WHERE code = '" . self::CREATED_CODE . "'");
        $this->setup->exec('DELETE FROM maa_language_core_language_settings WHERE language_id IN (' . self::FIRST_ID . ', ' . self::SECOND_ID . ', ' . self::THIRD_ID . ')');
        $this->setup->exec('DELETE FROM maa_language_core_languages WHERE id IN (' . self::FIRST_ID . ', ' . self::SECOND_ID . ', ' . self::THIRD_ID . ") OR code IN ('zxo', 'zxp', 'zxq')");
    }
}
