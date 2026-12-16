<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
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
 * without a `PDOException` raises `LanguageStorageException`, an unreadable row raises, and a duplicate code raises
 * `LanguageAlreadyExistsException` (simulated witnesses only; the actual matched-mutation and pagination contracts are
 * Integration tests). Ordering and pagination library exceptions propagate directly without being wrapped in
 * `LanguageStorageException`.
 */
final class PdoRepositoryFailureSemanticsTest extends TestCase
{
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
            $statement->method('closeCursor')->willReturn(true);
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
            'getByCodeForUpdate' => static fn() => $languages->getByCodeForUpdate('c'),
            'listAll' => static fn() => $languages->listAll(),
            'listActiveForSelect' => static fn() => (new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($pdo))->listActiveForSelect(),
            'findActiveById' => static fn() => (new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($pdo))->findActiveById(1),
            'search getByCode' => static fn() => (new \Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader($pdo))->getByCode('c'),
            'getByLanguageId' => static fn() => $settings->getByLanguageId(1),
            'getByLanguageCode' => static fn() => $settings->getByLanguageCode('c'),
            'getByIdWithContext' => static fn() => $context->getByIdWithContext(1),
            'getByCodeWithContext' => static fn() => $context->getByCodeWithContext('c'),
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
        $statement->method('closeCursor')->willReturn(true);
        $statement->method('execute')->willReturn(false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        foreach (self::singleRowLookups($pdo) as $name => $call) {
            try {
                $call();
                self::fail($name . ': a failed execute must raise, never read as no row.');
            } catch (LanguageStorageException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * The single-row lookups by id or code, including the five id/code reads that complete the public read surface.
     *
     * @return array<string, callable(): mixed>
     */
    private static function singleRowLookups(PDO $pdo): array
    {
        return [
            'getById' => static fn() => (new PdoLanguageRepository($pdo))->getById(1),
            'getByLanguageId' => static fn() => (new PdoLanguageSettingsRepository($pdo))->getByLanguageId(1),
            'getByIdWithContext' => static fn() => (new PdoLanguageContextQuery($pdo))->getByIdWithContext(1),
            'R1 findActiveById' => static fn() => (new PdoLanguageDirectoryReader($pdo))->findActiveById(1),
            'R2 getByCode' => static fn() => (new PdoLanguageSearchReader($pdo))->getByCode('en'),
            'R3 getByCodeWithContext' => static fn() => (new PdoLanguageContextQuery($pdo))->getByCodeWithContext('en'),
            'R4 getByLanguageCode' => static fn() => (new PdoLanguageSettingsRepository($pdo))->getByLanguageCode('en'),
            'R6 getByCodeForUpdate' => static fn() => (new PdoLanguageRepository($pdo))->getByCodeForUpdate('en'),
        ];
    }

    public function test_a_stored_row_that_cannot_be_read_raises_instead_of_being_skipped(): void
    {
        $statement = $this->statement(rows: [['id' => 1, 'name' => '', 'code' => 'en', 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00']]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        $this->expectException(LanguageStorageException::class);

        (new PdoLanguageRepository($pdo))->listAll();
    }

    public function test_a_duplicate_key_on_create_raises_language_already_exists(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($this->throwingStatement(1062));
        $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);

        foreach ([static fn() => $repository->create('N', 'en', true, null)] as $call) {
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
        $statement->method('closeCursor')->willReturn(true);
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

    public function test_a_thrown_duplicate_pair_on_a_non_exception_mode_connection_escapes_unchanged(): void
    {
        // A handler may throw a PDOException with 23000/1062 in ERRMODE_WARNING. The mode guard must prevent this
        // from being reclassified: the original throwable escapes unchanged as the library's execute never ran on a
        // connection that threw (the driver-threw/handler-threw distinction is the ERRMODE_EXCEPTION mode check).
        $handlerException = new PDOException('handler threw');
        $handlerException->errorInfo = ['23000', 1062, 'fake duplicate pair'];

        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->willThrowException($handlerException);
        $statement->expects(self::never())->method('errorInfo');

        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_WARNING);

        try {
            (new PdoLanguageRepository($pdo))->create('N', 'en', true, null);
            self::fail('Expected the handler exception to escape.');
        } catch (LanguageAlreadyExistsException) {
            self::fail('A handler PDOException must not be reclassified when the mode is not ERRMODE_EXCEPTION.');
        } catch (PDOException $e) {
            self::assertSame($handlerException, $e, 'the exact throwable escapes; errorInfo() is never called on the statement');
        }
    }

    public function test_a_thrown_duplicate_pair_on_a_silent_or_unknown_mode_connection_escapes_unchanged(): void
    {
        // A handler may throw a PDOException with 23000/1062 on a connection that is not in ERRMODE_EXCEPTION (silent
        // or an unknown mode value). The mode guard must prevent reclassification in both cases: the original throwable
        // escapes unchanged, execute() runs exactly once, and lastInsertId() is never called.
        foreach (['silent' => PDO::ERRMODE_SILENT, 'unknown mode 999' => 999] as $modeName => $mode) {
            $handlerException = new PDOException('handler threw in ' . $modeName);
            $handlerException->errorInfo = ['23000', 1062, 'fake duplicate pair'];

            $statement = $this->createMock(PDOStatement::class);
            $statement->expects(self::once())->method('execute')->willThrowException($handlerException);
            $statement->expects(self::never())->method('errorInfo');
            $statement->expects(self::never())->method('closeCursor');

            $pdo = $this->createMock(PDO::class);
            $pdo->method('prepare')->willReturn($statement);
            $pdo->method('getAttribute')->willReturn($mode);
            $pdo->expects(self::never())->method('lastInsertId');

            try {
                (new PdoLanguageRepository($pdo))->create('N', 'en', true, null);
                self::fail($modeName . ': expected the handler exception to escape.');
            } catch (LanguageAlreadyExistsException) {
                self::fail($modeName . ': a handler PDOException must not be reclassified when mode is not ERRMODE_EXCEPTION.');
            } catch (PDOException $e) {
                self::assertSame($handlerException, $e, $modeName . ': exact throwable escapes unchanged');
            }
        }
    }

    public function test_a_failed_insert_executes_once_and_never_reads_the_id_or_closes_the_cursor(): void
    {
        // After a failed INSERT (exception or false return) the statement execute() runs exactly once; closeCursor()
        // and lastInsertId() are never called because the INSERT did not succeed.
        foreach ([
            'thrown duplicate pair' => static function (self $t): PDOStatement {
                $e = new PDOException('duplicate');
                $e->errorInfo = ['23000', 1062, 'duplicate'];
                $stmt = $t->createMock(PDOStatement::class);
                $stmt->expects($t->once())->method('execute')->willThrowException($e);
                $stmt->method('errorInfo')->willReturn(['23000', 1062, 'duplicate']);
                $stmt->expects($t->never())->method('closeCursor');

                return $stmt;
            },
            'false return with FK errorInfo' => static function (self $t): PDOStatement {
                $stmt = $t->createMock(PDOStatement::class);
                $stmt->expects($t->once())->method('execute')->willReturn(false);
                $stmt->method('errorInfo')->willReturn(['23000', 1452, 'foreign key']);
                $stmt->expects($t->never())->method('closeCursor');

                return $stmt;
            },
        ] as $scenario => $makeStatement) {
            $statement = $makeStatement($this);
            $pdo = $this->createMock(PDO::class);
            $pdo->method('prepare')->willReturn($statement);
            $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_EXCEPTION);
            $pdo->expects($this->never())->method('lastInsertId');

            try {
                (new PdoLanguageRepository($pdo))->create('N', 'en', true, null);
                self::fail($scenario . ': expected an exception.');
            } catch (LanguageAlreadyExistsException|LanguageStorageException|PDOException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_a_disagreeing_or_missing_fresh_statement_errorInfo_preserves_the_original_exception(): void
    {
        // A thrown exception carrying 23000/1062 must escape unchanged when fresh statement errorInfo disagrees
        // (returns a different pair) or is missing (empty array — no pair at all). In every case: execute runs
        // exactly once; lastInsertId and closeCursor are never called; the original exception is preserved.
        $original = new PDOException('might be duplicate');
        $original->errorInfo = ['23000', 1062, 'possible duplicate'];

        foreach ([
            'disagreeing pair 23000/1452' => ['23000', 1452, 'foreign key — disagreement'],
            'empty fresh errorInfo' => [],
        ] as $scenario => $freshInfo) {
            $statement = $this->createMock(PDOStatement::class);
            $statement->expects(self::once())->method('execute')->willThrowException($original);
            $statement->expects($this->never())->method('closeCursor');
            $statement->method('errorInfo')->willReturn($freshInfo);

            $pdo = $this->createMock(PDO::class);
            $pdo->method('prepare')->willReturn($statement);
            $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_EXCEPTION);
            $pdo->expects($this->never())->method('lastInsertId');

            try {
                (new PdoLanguageRepository($pdo))->create('N', 'en', true, null);
                self::fail($scenario . ': Expected the original PDOException.');
            } catch (LanguageAlreadyExistsException) {
                self::fail($scenario . ': Disagreeing or missing evidence must not confirm the duplicate.');
            } catch (PDOException $e) {
                self::assertSame($original, $e, $scenario . ': the original exception escapes when fresh evidence disagrees or is missing');
            }
        }
    }

    public function test_a_confirmation_step_that_throws_preserves_the_original_exception(): void
    {
        // If the confirmation step (calling errorInfo() on the statement) itself throws — including a
        // LanguageAlreadyExistsException from an externally supplied statement — the original PDOException is
        // preserved and that throwable does not replace it.
        $original = new PDOException('might be duplicate');
        $original->errorInfo = ['23000', 1062, 'possible duplicate'];

        foreach ([
            'errorInfo throws RuntimeException' => new \RuntimeException('errorInfo failed'),
            'errorInfo throws LanguageAlreadyExistsException' => new LanguageAlreadyExistsException('en', null),
        ] as $scenario => $confirmationThrowable) {
            $statement = $this->createMock(PDOStatement::class);
            $statement->expects(self::once())->method('execute')->willThrowException($original);
            $statement->method('errorInfo')->willThrowException($confirmationThrowable);

            $pdo = $this->createStub(PDO::class);
            $pdo->method('prepare')->willReturn($statement);
            $pdo->method('getAttribute')->willReturn(PDO::ERRMODE_EXCEPTION);

            try {
                (new PdoLanguageRepository($pdo))->create('N', 'en', true, null);
                self::fail($scenario . ': expected the original PDOException.');
            } catch (LanguageAlreadyExistsException) {
                self::fail($scenario . ': a confirmation throwable must not replace the original PDOException.');
            } catch (PDOException $e) {
                self::assertSame($original, $e, $scenario . ': the original exception escapes when confirmation throws');
            }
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

        foreach (self::singleRowLookups($pdo) as $name => $call) {
            try {
                $call();
                self::fail($name . ': expected LanguageStorageException, never a null result.');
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

    public function test_a_duplicate_key_on_create_is_recognised_when_the_statement_fails_without_an_exception(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('closeCursor')->willReturn(true);
        $statement->method('execute')->willReturn(false);
        $statement->method('errorInfo')->willReturn(['23000', 1062, 'Duplicate entry']);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $repository = new PdoLanguageRepository($pdo);

        foreach ([static fn() => $repository->create('N', 'en', true, null)] as $call) {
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
        $statement->method('closeCursor')->willReturn(true);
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

    public function test_a_next_position_read_that_cannot_be_prepared_propagates_the_librarys_own_exception(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn(false);

        $failure = $this->libraryFailureOf(OrderingExecutionException::class, static fn(): int => (new PdoLanguageSettingsRepository($pdo))->getNextSortOrder());

        self::assertInstanceOf(OrderingExecutionException::class, $failure);
        self::assertNull($failure->getPrevious(), 'The library exception propagates directly; no package wrapper.');
    }

    public function test_a_move_whose_first_statement_cannot_be_prepared_propagates_the_librarys_own_exception(): void
    {
        // The transaction opens (true) and the move reaches its first statement, which cannot be prepared: the failure
        // is the ordering operation's own, not the transaction control's.
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('prepare')->willReturn(false);

        $failure = $this->libraryFailureOf(OrderingExecutionException::class, static fn(): bool => (new PdoLanguageSettingsRepository($pdo))->moveSortOrder(1, 2));

        self::assertInstanceOf(OrderingExecutionException::class, $failure);
        self::assertNull($failure->getPrevious(), 'The library exception propagates directly; no package wrapper.');
    }

    public function test_a_move_whose_transaction_cannot_be_opened_propagates_the_librarys_own_exception(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(false);
        $pdo->expects(self::never())->method('prepare');

        $failure = $this->libraryFailureOf(TransactionExecutionException::class, static fn(): bool => (new PdoLanguageSettingsRepository($pdo))->moveSortOrder(1, 2));

        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertNull($failure->getPrevious(), 'The library exception propagates directly; no package wrapper.');
    }

    /** @return array<string, array{callable(PDO): mixed, string, array<string, int|string>, bool}> */
    public static function identityLookups(): array
    {
        $directory = static fn(PDO $pdo) => new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($pdo);
        $search = static fn(PDO $pdo) => new \Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader($pdo);

        return [
            'R1 findActiveById' => [static fn(PDO $pdo) => $directory($pdo)->findActiveById(7), 'WHERE l.id = :id AND l.is_active = 1 LIMIT 1', ['id' => 7], false],
            'findActiveByCode' => [static fn(PDO $pdo) => $directory($pdo)->findActiveByCode('en-GB'), 'WHERE l.code = :code AND l.is_active = 1 LIMIT 1', ['code' => 'en-GB'], false],
            'R2 search getByCode' => [static fn(PDO $pdo) => $search($pdo)->getByCode('0123'), 'WHERE l.code = :code LIMIT 1', ['code' => '0123'], false],
            'search getById' => [static fn(PDO $pdo) => $search($pdo)->getById(7), 'WHERE l.id = :id LIMIT 1', ['id' => 7], false],
            'R3 getByCodeWithContext' => [static fn(PDO $pdo) => (new PdoLanguageContextQuery($pdo))->getByCodeWithContext('ar'), 'WHERE l.code = :code LIMIT 1', ['code' => 'ar'], false],
            'getByIdWithContext' => [static fn(PDO $pdo) => (new PdoLanguageContextQuery($pdo))->getByIdWithContext(7), 'WHERE l.id = :id LIMIT 1', ['id' => 7], false],
            'R4 getByLanguageCode' => [static fn(PDO $pdo) => (new PdoLanguageSettingsRepository($pdo))->getByLanguageCode('ar'), 'WHERE l.code = :code', ['code' => 'ar'], true],
            'getByLanguageId' => [static fn(PDO $pdo) => (new PdoLanguageSettingsRepository($pdo))->getByLanguageId(7), 'WHERE language_id = :language_id', ['language_id' => 7], true],
            'R6 getByCodeForUpdate' => [static fn(PDO $pdo) => (new PdoLanguageRepository($pdo))->getByCodeForUpdate('ar'), 'WHERE code = :code LIMIT 1 FOR UPDATE', ['code' => 'ar'], true],
            'getByIdForUpdate' => [static fn(PDO $pdo) => (new PdoLanguageRepository($pdo))->getByIdForUpdate(7), 'WHERE id = :id LIMIT 1 FOR UPDATE', ['id' => 7], true],
            'getByCode' => [static fn(PDO $pdo) => (new PdoLanguageRepository($pdo))->getByCode('ar'), 'WHERE code = :code LIMIT 1', ['code' => 'ar'], true],
            'getById' => [static fn(PDO $pdo) => (new PdoLanguageRepository($pdo))->getById(7), 'WHERE id = :id LIMIT 1', ['id' => 7], true],
        ];
    }

    /**
     * @param callable(PDO): mixed $lookup
     * @param array<string, int|string> $parameters
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('identityLookups')]
    public function test_each_id_and_code_lookup_is_one_statement_with_its_fixed_predicate_and_the_value_bound(callable $lookup, string $predicate, array $parameters, bool $closesCursor): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with($parameters)->willReturn(true);
        $statement->method('fetch')->willReturn(false);
        $statement->method('errorCode')->willReturn('00000');
        if ($closesCursor) {
            $statement->expects(self::once())->method('closeCursor')->willReturn(true);
        } else {
            $statement->method('closeCursor')->willReturn(true);
        }
        $pdo = $this->createMock(PDO::class);
        $sql = null;
        $pdo->expects(self::once())->method('prepare')->willReturnCallback(static function (string $prepared) use (&$sql, $statement): PDOStatement {
            $sql = $prepared;

            return $statement;
        });
        foreach (['query', 'exec', 'beginTransaction', 'commit', 'rollBack'] as $method) {
            $pdo->expects(self::never())->method($method);
        }

        self::assertNull($lookup($pdo), 'a miss is null');
        self::assertIsString($sql);
        self::assertStringContainsString($predicate, $sql);
        self::assertStringEndsWith(str_contains($predicate, 'FOR UPDATE') ? 'FOR UPDATE' : 'LIMIT 1', rtrim($sql));
        self::assertStringNotContainsString(str_contains($predicate, 'code') ? ':id' : ':code', $sql, 'one identity predicate, no lookup of the other key');
    }

    public function test_the_code_settings_lookup_joins_the_identity_and_the_id_lookup_does_not(): void
    {
        $sql = [];
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $prepared) use (&$sql): PDOStatement {
            $sql[] = $prepared;

            return $this->statement();
        });
        $settings = new PdoLanguageSettingsRepository($pdo);
        $settings->getByLanguageId(1);
        $settings->getByLanguageCode('en');
        self::assertCount(2, $sql);
        self::assertStringNotContainsString('JOIN', $sql[0]);
        self::assertStringContainsString('INNER JOIN maa_language_core_languages l', $sql[1]);
        self::assertStringContainsString('ON l.id = s.language_id', $sql[1]);
    }

    public function test_an_impossible_id_or_an_empty_code_finds_nothing_without_a_statement_except_the_locking_code_read(): void
    {
        $pdo = $this->createMock(PDO::class);
        foreach (['prepare', 'query', 'exec', 'beginTransaction', 'commit', 'rollBack'] as $method) {
            $pdo->expects(self::never())->method($method);
        }
        $directory = new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($pdo);
        self::assertNull($directory->findActiveById(0));
        self::assertNull($directory->findActiveById(-1));
        self::assertNull((new \Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader($pdo))->getByCode(''));
        self::assertNull((new PdoLanguageContextQuery($pdo))->getByCodeWithContext(''));
        self::assertNull((new PdoLanguageSettingsRepository($pdo))->getByLanguageCode(''));

        $locking = $this->createMock(PDO::class);
        $locking->expects(self::once())->method('prepare')->willReturn($this->statement());
        self::assertNull((new PdoLanguageRepository($locking))->getByCodeForUpdate(''), 'no new empty-input fast path in the locking counterpart');
    }

    public function test_a_required_cursor_close_failure_of_a_found_row_is_a_storage_failure_not_a_result(): void
    {
        $language = ['id' => 1, 'name' => 'English', 'code' => 'en', 'is_active' => 1, 'fallback_language_id' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => null];
        $settingsRow = ['language_id' => 1, 'direction' => 'ltr', 'icon' => '', 'sort_order' => 1];
        foreach ([
            'getByCodeForUpdate' => [$language, static fn(PDO $pdo) => (new PdoLanguageRepository($pdo))->getByCodeForUpdate('en')],
            'getByLanguageCode' => [$settingsRow, static fn(PDO $pdo) => (new PdoLanguageSettingsRepository($pdo))->getByLanguageCode('en')],
        ] as $name => [$row, $lookup]) {
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('execute')->willReturn(true);
            $statement->method('errorCode')->willReturn('00000');
            $statement->method('fetch')->willReturnOnConsecutiveCalls($row, false);
            $statement->method('closeCursor')->willReturn(false);
            $pdo = $this->createStub(PDO::class);
            $pdo->method('prepare')->willReturn($statement);
            try {
                $lookup($pdo);
                self::fail($name . ' must raise when its cursor cannot be closed');
            } catch (LanguageStorageException $failure) {
                self::assertStringContainsString('cursor', $failure->getMessage(), $name);
            }
        }
    }

    public function test_the_code_settings_lookup_keeps_the_raw_icon_and_direction(): void
    {
        $pdo = $this->pdoReturning(['language_id' => 4, 'direction' => 'rtl', 'icon' => '', 'sort_order' => 3], 'prepare');
        $found = (new PdoLanguageSettingsRepository($pdo))->getByLanguageCode('ar');
        self::assertNotNull($found);
        self::assertSame([4, \Maatify\LanguageCore\Enum\TextDirectionEnum::Rtl, '', 3], [$found->languageId, $found->direction, $found->icon, $found->sortOrder]);
    }

    /**
     * @template T of \Throwable
     * @param class-string<T> $class
     * @return T
     */
    private function libraryFailureOf(string $class, callable $operation): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $failure) {
            self::assertInstanceOf($class, $failure, 'The library\'s exception propagates directly; no package wrapper.');

            return $failure;
        }

        self::fail('Expected ' . $class . '.');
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
        $statement->method('closeCursor')->willReturn(true);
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
        $statement->method('closeCursor')->willReturn(true);
        $statement->method('execute')->willThrowException($exception);
        // Confirmation step in create() calls errorInfo() after catching the exception; return the same pair.
        $statement->method('errorInfo')->willReturn(['23000', $driverCode, 'duplicate']);

        return $statement;
    }
}
