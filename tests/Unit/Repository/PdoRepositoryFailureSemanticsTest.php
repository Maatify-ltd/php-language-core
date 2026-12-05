<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\PhpPersistence\Ordering\Exception\OrderingExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Failure and mutation-outcome contract of the PDO repositories, on a mocked connection: a statement that fails
 * without a `PDOException` raises `LanguageStorageException`, an unreadable row raises, an update reports whether a
 * target matched (also when nothing changed), a duplicate code raises `LanguageAlreadyExistsException`.
 */
final class PdoRepositoryFailureSemanticsTest extends TestCase
{
    public function test_out_of_column_sort_orders_are_refused_before_sql_even_for_a_missing_target(): void
    {
        if (PHP_INT_SIZE === 4) {
            // All representable PHP ints are inside the column on 32-bit PHP.
            self::assertSame(2147483647, PHP_INT_MAX);
            self::assertSame(-2147483647 - 1, PHP_INT_MIN);
            return;
        }

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::never())->method('prepare');
        $pdo->expects(self::never())->method('query');
        $pdo->expects(self::never())->method('exec');
        $settings = new PdoLanguageSettingsRepository($pdo);
        foreach ([1, 999] as $id) {
            foreach ([2147483647 + 1, -2147483647 - 2] as $position) {
                try {
                    $settings->updateSortOrder($id, $position);
                    self::fail('Expected invalid sort_order before SQL');
                } catch (LanguageCoreInvalidArgumentException $failure) {
                    self::assertStringContainsString('sort_order', $failure->getMessage());
                }
            }
        }
    }

    public function test_initial_sort_order_outside_signed_int_fails_before_sql(): void
    {
        if (PHP_INT_SIZE === 4) {
            self::assertSame(2147483647, PHP_INT_MAX);
            return;
        }
        $pdo = $this->createMock(PDO::class);
        foreach (['prepare', 'query', 'exec', 'beginTransaction', 'commit', 'rollBack'] as $method) {
            $pdo->expects(self::never())->method($method);
        }
        $settings = new PdoLanguageSettingsRepository($pdo);
        foreach ([2147483647 + 1, -2147483647 - 2] as $position) {
            try {
                $settings->upsert(999, \Maatify\LanguageCore\Enum\TextDirectionEnum::Ltr, null, $position);
                self::fail('Expected invalid initial sort_order before SQL');
            } catch (LanguageCoreInvalidArgumentException $failure) {
                self::assertStringContainsString('sort_order', $failure->getMessage());
            }
        }
    }

    public function test_upsert_does_not_manage_a_transaction_or_make_a_followup_statement(): void
    {
        foreach ([null, 7] as $initial) {
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('execute')->willReturn(true);
            $pdo = $this->createMock(PDO::class);
            $pdo->expects(self::once())->method('prepare')->willReturn($statement);
            foreach (['query', 'exec', 'beginTransaction', 'commit', 'rollBack'] as $method) {
                $pdo->expects(self::never())->method($method);
            }
            self::assertTrue((new PdoLanguageSettingsRepository($pdo))->upsert(1, \Maatify\LanguageCore\Enum\TextDirectionEnum::Ltr, null, $initial));
        }
    }

    public function test_a_statement_that_cannot_be_prepared_raises_a_storage_exception_on_every_read_and_write(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn(false);
        $pdo->method('query')->willReturn(false);

        $languages = new PdoLanguageRepository($pdo);
        $settings = new PdoLanguageSettingsRepository($pdo);
        $context = new PdoLanguageContextQuery($pdo);

        $calls = [
            'create' => static fn() => $languages->create('N', 'c', true, null),
            'getById' => static fn() => $languages->getById(1),
            'getByCode' => static fn() => $languages->getByCode('c'),
            'listAll' => static fn() => $languages->listAll(),
            'listActiveForSelect' => static fn() => (new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($pdo))->listActiveForSelect(),
            'setActive' => static fn() => $languages->setActive(1, true),
            'updateName' => static fn() => $languages->updateName(1, 'n'),
            'getByLanguageId' => static fn() => $settings->getByLanguageId(1),
            'updateDirection' => static fn() => $settings->updateDirection(1, \Maatify\LanguageCore\Enum\TextDirectionEnum::Rtl),
            'getByIdWithContext' => static fn() => $context->getByIdWithContext(1),
            'listAllWithContext' => static fn() => $context->listAllWithContext(),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail($name . ' must raise when the statement cannot be prepared');
            } catch (LanguageStorageException $e) {
                self::assertInstanceOf(LanguageCoreExceptionInterface::class, $e, $name);
            }
        }
    }

    public function test_a_statement_that_fails_to_execute_raises_a_storage_exception(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        $this->expectException(LanguageStorageException::class);

        (new PdoLanguageRepository($pdo))->getById(1);
    }

    public function test_a_stored_row_that_cannot_be_read_raises_instead_of_being_skipped(): void
    {
        $statement = $this->statement(rows: [['id' => 1, 'name' => '', 'code' => 'en', 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00']]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        $this->expectException(LanguageStorageException::class);

        (new PdoLanguageRepository($pdo))->listAll();
    }

    public function test_an_update_that_changed_a_row_reports_a_match_without_a_second_read(): void
    {
        $update = $this->statement(rowCount: 1);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($update);

        self::assertTrue((new PdoLanguageRepository($pdo))->setActive(5, false));
    }

    public function test_an_update_that_changed_nothing_on_an_existing_language_still_reports_a_match(): void
    {
        $update = $this->statement(rowCount: 0);
        $exists = $this->statement(column: '1');
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($update, $exists);

        self::assertTrue((new PdoLanguageRepository($pdo))->updateName(5, 'Same Name'));
    }

    public function test_an_update_of_a_missing_language_reports_no_match(): void
    {
        $update = $this->statement(rowCount: 0);
        $exists = $this->statement(column: false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($update, $exists);

        self::assertFalse((new PdoLanguageRepository($pdo))->clearFallbackLanguage(404));
    }

    public function test_a_settings_update_reports_whether_the_settings_row_matched(): void
    {
        $update = $this->statement(rowCount: 0);
        $exists = $this->statement(column: false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($update, $exists);

        self::assertFalse((new PdoLanguageSettingsRepository($pdo))->updateIcon(9, null));
    }

    public function test_a_duplicate_key_on_create_or_code_update_raises_language_already_exists(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($this->throwingStatement(1062));
        $repository = new PdoLanguageRepository($pdo);

        foreach ([static fn() => $repository->create('N', 'en', true, null), static fn() => $repository->updateCode(1, 'en')] as $call) {
            try {
                $call();
                self::fail('Expected LanguageAlreadyExistsException.');
            } catch (LanguageAlreadyExistsException $e) {
                self::assertInstanceOf(PDOException::class, $e->getPrevious(), 'the driver error is kept as the cause');
                self::assertSame(1062, $e->getPrevious()->errorInfo[1] ?? null);
            }
        }
    }

    public function test_an_empty_name_or_code_is_refused_before_any_statement_is_run(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::never())->method('execute');

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::never())->method('prepare')->willReturn($statement);
        $pdo->expects(self::never())->method('query');
        $pdo->expects(self::never())->method('exec');
        $pdo->expects(self::never())->method('lastInsertId');

        $repository = new PdoLanguageRepository($pdo);

        foreach ([
            'create with an empty name' => static fn() => $repository->create('', 'xx', true, null),
            'create with an empty code' => static fn() => $repository->create('Name', '', true, null),
            'updateName with an empty name' => static fn() => $repository->updateName(1, ''),
            'updateCode with an empty code' => static fn() => $repository->updateCode(1, ''),
        ] as $case => $call) {
            try {
                $call();
                self::fail($case . ': expected LanguageCoreInvalidArgumentException.');
            } catch (LanguageCoreInvalidArgumentException $exception) {
                self::assertStringContainsString('must not be empty', $exception->getMessage(), $case);
                self::assertNull($exception->getPrevious(), $case . ': no driver failure is invented');
            }
        }
    }

    public function test_any_other_database_error_propagates_unchanged(): void
    {
        $original = new PDOException('foreign key');
        $original->errorInfo = ['23000', 1452, 'foreign key'];
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($this->throwingStatement(1452, $original));

        try {
            (new PdoLanguageRepository($pdo))->create('N', 'en', true, 999);
            self::fail('Expected the original PDOException.');
        } catch (PDOException $e) {
            self::assertSame($original, $e);
        }
    }

    public function test_an_error_after_a_successfully_read_row_is_not_the_end_of_the_results(): void
    {
        $row = ['id' => 1, 'name' => 'English', 'code' => 'en', 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00'];
        $statement = $this->statement(rows: [$row], errorCode: 'HY000');
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        $this->expectException(LanguageStorageException::class);

        (new PdoLanguageRepository($pdo))->listAll();
    }

    public function test_a_normal_end_of_results_after_rows_is_not_an_error(): void
    {
        $row = ['id' => 1, 'name' => 'English', 'code' => 'en', 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00'];
        $statement = $this->statement(rows: [$row, $row]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        self::assertCount(2, (new PdoLanguageRepository($pdo))->listAll()->items);
    }

    public function test_a_failed_single_row_read_raises_instead_of_reporting_no_row(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(fn() => $this->statement(errorCode: 'HY000'));

        foreach ([
            static fn() => (new PdoLanguageRepository($pdo))->getById(1),
            static fn() => (new PdoLanguageSettingsRepository($pdo))->getByLanguageId(1),
            static fn() => (new PdoLanguageContextQuery($pdo))->getByCodeWithContext('en'),
        ] as $call) {
            try {
                $call();
                self::fail('Expected LanguageStorageException.');
            } catch (LanguageStorageException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_a_row_that_does_not_exist_is_still_no_row_when_the_read_succeeded(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($this->statement());

        self::assertNull((new PdoLanguageRepository($pdo))->getById(404));
    }

    public function test_a_failed_existence_read_after_a_zero_row_update_raises(): void
    {
        $update = $this->statement(rowCount: 0);
        $exists = $this->statement(column: false, errorCode: 'HY000');
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($update, $exists);

        $this->expectException(LanguageStorageException::class);

        (new PdoLanguageRepository($pdo))->setActive(5, true);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unreadableLanguageRows(): array
    {
        $ok = ['id' => 1, 'name' => 'English', 'code' => 'en', 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00'];

        return [
            'id as a decimal string' => [['id' => '1.5'] + $ok],
            'id as an exponent string' => [['id' => '1e0'] + $ok],
            'id zero' => [['id' => 0] + $ok],
            'name empty' => [['name' => ''] + $ok],
            'name not a string' => [['name' => 5] + $ok],
            'code empty' => [['code' => ''] + $ok],
            'created_at missing' => [['created_at' => null] + $ok],
            'updated_at not a string' => [['updated_at' => 12345] + $ok],
            'fallback zero' => [['fallback_language_id' => 0] + $ok],
            'fallback not numeric' => [['fallback_language_id' => 'x'] + $ok],
            'icon not a string' => [['icon' => 7] + $ok],
            'direction empty (empty ENUM value)' => [['direction' => ''] + $ok],
            'direction unknown' => [['direction' => 'up'] + $ok],
            'direction not a string' => [['direction' => 1] + $ok],
            'is_active two' => [['is_active' => '2'] + $ok],
        ];
    }

    /** @param array<string, mixed> $row */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableLanguageRows')]
    public function test_a_language_row_with_a_value_the_package_does_not_accept_raises_in_both_mappers(array $row): void
    {
        foreach ([
            fn() => (new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($this->pdoReturning($row, 'query')))->listActiveForSelect(),
            fn() => (new PdoLanguageContextQuery($this->pdoReturning($row, 'query')))->listAllWithContext(),
            fn() => (new PdoLanguageRepository($this->pdoReturning($row, 'prepare')))->getById(1),
        ] as $read) {
            try {
                $read();
                self::fail('Expected LanguageStorageException.');
            } catch (LanguageStorageException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_the_settings_dto_keeps_an_empty_icon_as_stored(): void
    {
        $row = ['language_id' => 1, 'direction' => 'ltr', 'icon' => '', 'sort_order' => 2];

        self::assertSame('', (new PdoLanguageSettingsRepository($this->pdoReturning($row, 'prepare')))->getByLanguageId(1)?->icon);
    }

    public function test_values_are_read_exactly_as_stored(): void
    {
        $row = ['id' => '7', 'name' => 'English', 'code' => 'en', 'is_active' => '1', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => null, 'fallback_language_id' => '3', 'icon' => '', 'direction' => 'rtl'];

        $dto = (new PdoLanguageContextQuery($this->pdoReturning($row, 'prepare')))->getByIdWithContext(7);

        self::assertNotNull($dto);
        self::assertSame(7, $dto->id);
        self::assertSame(3, $dto->fallbackLanguageId);
        self::assertNull($dto->icon, 'a LanguageDTO reads an empty icon as null, as before this wave');
        self::assertSame('rtl', $dto->direction);
        self::assertNull($dto->updatedAt);
    }

    public function test_a_language_without_a_settings_row_keeps_a_null_direction(): void
    {
        $row = ['id' => 1, 'name' => 'English', 'code' => 'en', 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00', 'direction' => null, 'icon' => null];

        self::assertNull((new PdoLanguageContextQuery($this->pdoReturning($row, 'prepare')))->getByIdWithContext(1)?->direction);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unreadableSettingsRows(): array
    {
        $ok = ['language_id' => 1, 'direction' => 'ltr', 'icon' => null, 'sort_order' => 3];

        return [
            'language id zero' => [['language_id' => 0] + $ok],
            'direction empty' => [['direction' => ''] + $ok],
            'direction unknown' => [['direction' => 'up'] + $ok],
            'sort order decimal' => [['sort_order' => '1.5'] + $ok],
            'sort order missing' => [['sort_order' => null] + $ok],
            'icon not a string' => [['icon' => 9] + $ok],
        ];
    }

    /** @param array<string, mixed> $row */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableSettingsRows')]
    public function test_a_settings_row_with_a_value_the_package_does_not_accept_raises(array $row): void
    {
        $this->expectException(LanguageStorageException::class);

        (new PdoLanguageSettingsRepository($this->pdoReturning($row, 'prepare')))->getByLanguageId(1);
    }

    public function test_a_duplicate_key_is_recognised_when_the_statement_fails_without_an_exception(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(false);
        $statement->method('errorInfo')->willReturn(['23000', 1062, 'Duplicate entry']);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $repository = new PdoLanguageRepository($pdo);

        foreach ([static fn() => $repository->create('N', 'en', true, null), static fn() => $repository->updateCode(1, 'en')] as $call) {
            try {
                $call();
                self::fail('Expected LanguageAlreadyExistsException.');
            } catch (LanguageAlreadyExistsException $e) {
                self::assertInstanceOf(PDOException::class, $e->getPrevious(), 'a cause is built from the statement error info');
                self::assertSame(1062, $e->getPrevious()->errorInfo[1] ?? null);
                self::assertSame('23000', $e->getPrevious()->errorInfo[0] ?? null);
            }
        }
    }

    public function test_a_foreign_key_error_without_an_exception_is_a_storage_failure_not_a_duplicate_code(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(false);
        $statement->method('errorInfo')->willReturn(['23000', 1452, 'a foreign key constraint fails']);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        try {
            (new PdoLanguageRepository($pdo))->create('N', 'en', true, 999);
            self::fail('Expected LanguageStorageException.');
        } catch (LanguageStorageException $e) {
            self::assertSame(LanguageStorageException::class, $e::class, 'a foreign key error is a plain storage failure, never a duplicate code');
            self::assertInstanceOf(PDOException::class, $e->getPrevious());
            self::assertSame(1452, $e->getPrevious()->errorInfo[1] ?? null);
        }
    }

    public function test_a_next_position_read_that_cannot_be_prepared_is_a_storage_failure_with_the_librarys_cause(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn(false);

        $failure = $this->storageFailureOf(static fn(): int => (new PdoLanguageSettingsRepository($pdo))->getNextSortOrder());

        self::assertStringContainsString('getNextSortOrder', $failure->getMessage());
        self::assertInstanceOf(OrderingExecutionException::class, $failure->getPrevious());
    }

    public function test_a_move_whose_first_statement_cannot_be_prepared_is_a_storage_failure_with_the_librarys_cause(): void
    {
        // The transaction opens (true) and the move reaches its first statement, which cannot be prepared: the failure
        // is the ordering operation's own, not the transaction control's.
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('prepare')->willReturn(false);

        $failure = $this->storageFailureOf(static fn(): bool => (new PdoLanguageSettingsRepository($pdo))->moveSortOrder(1, 2));

        self::assertStringContainsString('moveSortOrder', $failure->getMessage());
        self::assertInstanceOf(OrderingExecutionException::class, $failure->getPrevious());
    }

    public function test_a_move_whose_transaction_cannot_be_opened_is_a_storage_failure_with_the_transaction_cause(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(false);
        $pdo->expects(self::never())->method('prepare');

        $failure = $this->storageFailureOf(static fn(): bool => (new PdoLanguageSettingsRepository($pdo))->moveSortOrder(1, 2));

        self::assertStringContainsString('moveSortOrder', $failure->getMessage());
        self::assertInstanceOf(TransactionExecutionException::class, $failure->getPrevious());
    }

    private function storageFailureOf(callable $operation): LanguageStorageException
    {
        try {
            $operation();
        } catch (LanguageStorageException $failure) {
            self::assertInstanceOf(LanguageCoreExceptionInterface::class, $failure);
            self::assertNotNull($failure->getPrevious(), 'The cause the library reported is kept.');
            self::assertNotInstanceOf(PDOException::class, $failure->getPrevious(), 'No driver error is invented.');

            return $failure;
        }

        self::fail('Expected LanguageStorageException.');
    }

    /**
     * @param array<string, mixed> $row
     * @return PDO&Stub
     */
    private function pdoReturning(array $row, string $method): PDO
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method($method)->willReturn($this->statement(rows: [$row]));

        return $pdo;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return PDOStatement&Stub
     */
    private function statement(array $rows = [], int $rowCount = 0, string|false $column = false, string $errorCode = '00000'): PDOStatement
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('errorCode')->willReturn($errorCode);
        $statement->method('execute')->willReturn(true);
        $statement->method('rowCount')->willReturn($rowCount);
        $statement->method('fetchColumn')->willReturn($column);
        $statement->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);

        return $statement;
    }

    /** @return PDOStatement&Stub */
    private function throwingStatement(int $driverCode, ?PDOException $exception = null): PDOStatement
    {
        if ($exception === null) {
            $exception = new PDOException('duplicate');
            $exception->errorInfo = ['23000', $driverCode, 'duplicate'];
        }
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willThrowException($exception);

        return $statement;
    }
}
