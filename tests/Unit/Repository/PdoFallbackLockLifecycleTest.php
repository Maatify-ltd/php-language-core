<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Lifecycle of the connection-scoped fallback lock of `PdoLanguageRepository::linkFallbackUnlessCycle`, on statement
 * doubles: every scripted statement is asserted by the SQL that prepared it, and every execute, fetch, rowCount and
 * close is recorded. A normal result is returned only when this call has proven the release of a lock it acquired;
 * a failure of the work keeps its original throwable even when the cleanup fails too.
 */
final class PdoFallbackLockLifecycleTest extends TestCase
{
    /** @var list<string> */
    private array $preparedSql = [];

    /** @var list<string> */
    private array $queriedSql = [];

    /** @var list<string> */
    private array $operations = [];

    public function test_a_release_that_reports_zero_does_not_return_a_normal_result(): void
    {
        $pdo = $this->pdoLinking($this->release(0));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A release result of 0 must not be reported as a successful link.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock release', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            self::assertSame(['RELEASE_LOCK:fetch', 'RELEASE_LOCK:close'], $this->operationsFor('RELEASE_LOCK'));
        }
    }

    public function test_a_release_query_that_throws_raises_that_same_exception(): void
    {
        $original = new PDOException('release failed');
        $pdo = $this->pdoLinking($original);

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The release failure must not be swallowed.');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure, 'the exception thrown by the release is kept by identity');
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_cursor_close_failure_after_acquisition_still_attempts_the_release(): void
    {
        $original = new \ErrorException('a Host warning handler threw during closeCursor');
        $pdo = $this->pdoLinking($this->release(1), $this->lock(1, closeFailure: $original));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A cursor failure after acquisition must not end with a normal result.');
        } catch (\ErrorException $failure) {
            self::assertSame($original, $failure);
            self::assertSame(['GET_LOCK:execute', 'GET_LOCK:fetch', 'GET_LOCK:close'], $this->operationsFor('GET_LOCK'), 'the acquisition was recorded before its close');
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries(), 'the confirmed acquisition is released once');
            $this->assertNoWrite();
        }
    }

    public function test_a_cursor_close_that_returns_false_after_acquisition_does_not_return_a_normal_result(): void
    {
        $pdo = $this->pdoLinking($this->release(1), $this->lock(1, closeResult: false));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A closeCursor that returns false must not be ignored.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock cursor', $failure->getMessage());
            self::assertSame(['GET_LOCK:execute', 'GET_LOCK:fetch', 'GET_LOCK:close'], $this->operationsFor('GET_LOCK'));
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            $this->assertNoWrite();
        }
    }

    public function test_a_cursor_close_failure_of_the_release_statement_is_not_ignored(): void
    {
        $original = new \ErrorException('a Host warning handler threw during the release close');
        $pdo = $this->pdoLinking($this->release(1, closeFailure: $original));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A closeCursor failure after the release must not be ignored.');
        } catch (\ErrorException $failure) {
            self::assertSame($original, $failure);
            self::assertContains('RELEASE_LOCK:close', $this->operationsFor('RELEASE_LOCK'), 'the release cursor really failed to close');
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries(), 'the release is never repeated');
        }
    }

    public function test_a_work_failure_with_successful_cleanup_keeps_its_instance(): void
    {
        $primary = new PDOException('the locking read failed');
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([], executeFailure: $primary)],
        ], $this->release(1));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The primary failure must be raised.');
        } catch (\Throwable $failure) {
            self::assertSame($primary, $failure, 'a successful cleanup must not replace the original throwable');
            self::assertSame(['FOR_UPDATE:execute', 'FOR_UPDATE:close'], $this->operationsFor('FOR_UPDATE'), 'a failed read closes its cursor once');
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_work_failure_with_a_failing_cleanup_keeps_its_instance(): void
    {
        $primary = new PDOException('the locking read failed');
        $cleanup = new \ErrorException('a Host warning handler threw during RELEASE_LOCK');
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([], executeFailure: $primary)],
        ], $this->release(1, closeFailure: $cleanup));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The primary failure must be raised.');
        } catch (\Throwable $failure) {
            self::assertSame($primary, $failure, 'the cleanup throwable must not replace the original throwable');
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries(), 'exactly one release attempt is made');
            self::assertContains('RELEASE_LOCK:close', $this->operationsFor('RELEASE_LOCK'), 'the cleanup really failed');
        }
    }

    public function test_a_storage_failure_keeps_its_instance_when_the_release_fails_too(): void
    {
        $primary = LanguageStorageException::statementFailed('execute');
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([], executeFailure: $primary)],
        ], $this->release(0));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The primary storage failure must be raised.');
        } catch (\Throwable $failure) {
            self::assertSame($primary, $failure);
            self::assertSame(['FOR_UPDATE:execute', 'FOR_UPDATE:close'], $this->operationsFor('FOR_UPDATE'));
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_failed_write_keeps_its_exception_when_the_release_fails_too(): void
    {
        $primary = new PDOException('the update failed');
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => null]])],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => null]])],
            ['UPDATE maa_language_core_languages SET fallback_language_id', $this->write(executeFailure: $primary)],
        ], $this->release(0));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The write failure must be raised.');
        } catch (\Throwable $failure) {
            self::assertSame($primary, $failure);
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            self::assertSame(['UPDATE:execute'], $this->operationsFor('UPDATE'));
        }
    }

    public function test_an_unconfirmed_acquisition_neither_writes_nor_releases_a_lock(): void
    {
        $pdo = $this->pdo([['GET_LOCK', $this->lock(0)]]);

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('An unconfirmed acquisition must fail.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock', $failure->getMessage());
            self::assertCount(1, $this->lockPrepares(), 'one acquisition statement');
            self::assertSame([], $this->queriedSql, 'no lock that was not proven acquired is released');
            self::assertSame(['GET_LOCK:execute', 'GET_LOCK:fetch', 'GET_LOCK:close'], $this->operationsFor('GET_LOCK'));
            $this->assertNoWrite();
        }
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function unsuccessfulAcquisitionResults(): iterable
    {
        yield 'zero' => [0, true];
        yield 'sql null' => [null, true];
        yield 'malformed' => ['yes', true];
        yield 'false' => [false, true];
        yield 'no row' => [null, false];
    }

    #[DataProvider('unsuccessfulAcquisitionResults')]
    public function test_only_an_affirmative_acquisition_result_starts_the_work(mixed $value, bool $withRow = true): void
    {
        $pdo = $this->pdo([['GET_LOCK', $withRow ? $this->lock($value) : $this->lockNoRow()]]);

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('Only 1 or "1" proves the acquisition.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock', $failure->getMessage());
            self::assertSame([], $this->queriedSql, 'an unproven acquisition is never released');
            $this->assertNoWrite();
        }
    }

    public function test_a_failed_acquisition_execute_closes_the_cursor_and_never_releases(): void
    {
        $original = new PDOException('GET_LOCK failed');
        $pdo = $this->pdo([['GET_LOCK', $this->lock(executeFailure: $original)]]);

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The acquisition failure must be raised.');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure);
            self::assertSame(['GET_LOCK:execute', 'GET_LOCK:close'], $this->operationsFor('GET_LOCK'), 'the abandoned statement is closed once');
            self::assertSame([], $this->queriedSql, 'no ownership was proven');
            $this->assertNoWrite();
        }
    }

    public function test_a_failed_acquisition_fetch_closes_the_cursor_and_never_releases(): void
    {
        $original = new PDOException('the GET_LOCK row could not be read');
        $pdo = $this->pdo([['GET_LOCK', $this->lock(fetchFailure: $original)]]);

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The acquisition read failure must be raised.');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure);
            self::assertSame(['GET_LOCK:execute', 'GET_LOCK:fetch', 'GET_LOCK:close'], $this->operationsFor('GET_LOCK'));
            self::assertSame([], $this->queriedSql);
            $this->assertNoWrite();
        }
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function unsuccessfulReleaseResults(): iterable
    {
        yield 'zero' => [0, true];
        yield 'sql null' => [null, true];
        yield 'malformed' => ['yes', true];
        yield 'false' => [false, true];
        yield 'no row' => [null, false];
    }

    #[DataProvider('unsuccessfulReleaseResults')]
    public function test_only_an_affirmative_release_result_is_a_normal_result(mixed $value, bool $withRow = true): void
    {
        $pdo = $this->pdoLinking($withRow ? $this->release($value) : $this->releaseNoRow());

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('Only 1 or "1" proves the release.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock release', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries(), 'the release is attempted once');
        }
    }

    /**
     * Shape of the current release statement. This is deliberately separate from the RED evidence: the statement
     * double above accepts both this aliased form and the old BASE literal so RED proves behaviour, not SQL spelling.
     */
    #[Group('current-sql-shape')]
    public function test_the_current_release_query_aliases_the_read_value(): void
    {
        $pdo = $this->pdoLinking($this->release(1));
        (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);

        self::assertSame(['RELEASE_LOCK'], $this->releaseQueries(), 'exactly one release query');
        self::assertStringEndsWith('AS released', $this->queriedSql[0] ?? '', 'the current implementation reads an aliased scalar');
    }

    /** @return iterable<string, array{int|string}> */
    public static function affirmativeLockResults(): iterable
    {
        yield 'integer' => [1];
        yield 'numeric string' => ['1'];
    }

    #[DataProvider('affirmativeLockResults')]
    public function test_an_affirmative_acquisition_and_release_result_is_a_normal_result(int|string $result): void
    {
        $pdo = $this->pdoLinking($this->release($result), $this->lock($result));

        self::assertTrue((new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2));
        self::assertCount(1, $this->lockPrepares(), 'one acquisition statement');
        self::assertCount(1, $this->writePrepares(), 'one fallback write');
        self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        self::assertSame(
            ['GET_LOCK:execute', 'GET_LOCK:fetch', 'GET_LOCK:close', 'FOR_UPDATE:execute', 'FOR_UPDATE:fetch', 'FOR_UPDATE:close', 'FOR_UPDATE:execute', 'FOR_UPDATE:fetch', 'FOR_UPDATE:close', 'UPDATE:execute', 'UPDATE:rowCount', 'RELEASE_LOCK:fetch', 'RELEASE_LOCK:close'],
            $this->operations,
            'each fallback statement is closed once and the lock is released once',
        );
    }

    public function test_a_failed_release_query_raises_the_statement_failure(): void
    {
        $pdo = $this->pdoLinking(false);

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A release that cannot be queried must not end with a normal result.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('query', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_release_read_that_ends_with_an_error_code_is_not_a_normal_result(): void
    {
        $pdo = $this->pdoLinking($this->releaseNoRow(errorCode: '21S01'));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('An error code at the end of the release result must be raised.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('read (SQLSTATE 21S01)', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK:fetch', 'RELEASE_LOCK:close'], $this->operationsFor('RELEASE_LOCK'));
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_release_fetch_that_throws_closes_its_cursor_once_and_keeps_the_exception(): void
    {
        $original = new PDOException('the release row could not be read');
        $pdo = $this->pdoLinking($this->release(1, fetchFailure: $original));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The release read failure must be raised.');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure);
            self::assertSame(['RELEASE_LOCK:fetch', 'RELEASE_LOCK:close'], $this->operationsFor('RELEASE_LOCK'));
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_release_close_that_returns_false_is_not_a_normal_result(): void
    {
        $pdo = $this->pdoLinking($this->release(1, closeResult: false));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A failed release close must not be ignored.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock cursor', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
        }
    }

    public function test_a_release_failure_after_a_cycle_is_raised_instead_of_null(): void
    {
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => 2]])],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => 1]])],
        ], $this->release(0));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A refused cycle still has to prove the release.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock release', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            $this->assertNoWrite();
        }
    }

    public function test_a_release_failure_after_a_missing_target_is_raised_instead_of_false(): void
    {
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([])],
        ], $this->release(0));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A missing target still has to prove the release.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock release', $failure->getMessage());
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            $this->assertNoWrite();
        }
    }

    public function test_a_locking_read_close_failure_stops_the_chain_and_releases(): void
    {
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => 2]], closeResult: false)],
        ], $this->release(1));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('A failed close of a locking read must stop the chain.');
        } catch (LanguageStorageException $failure) {
            self::assertStringContainsString('fallback lock cursor', $failure->getMessage());
            self::assertSame(['FOR_UPDATE:execute', 'FOR_UPDATE:fetch', 'FOR_UPDATE:close'], $this->operationsFor('FOR_UPDATE'), 'the chain did not continue after the failed close');
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            $this->assertNoWrite();
        }
    }

    public function test_a_locking_read_failure_closes_its_cursor_and_releases(): void
    {
        $primary = new PDOException('the locking read failed');
        $pdo = $this->pdo([
            ['GET_LOCK', $this->lock()],
            ['FOR UPDATE', $this->lockingRead([], fetchFailure: $primary)],
        ], $this->release(1));

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(1, 2);
            self::fail('The locking read failure must be raised.');
        } catch (PDOException $failure) {
            self::assertSame($primary, $failure);
            self::assertSame(['FOR_UPDATE:execute', 'FOR_UPDATE:fetch', 'FOR_UPDATE:close'], $this->operationsFor('FOR_UPDATE'));
            self::assertSame(['RELEASE_LOCK'], $this->releaseQueries());
            $this->assertNoWrite();
        }
    }

    /**
     * @param list<array{string, PDOStatement}> $script SQL fragment and statement for each expected prepare
     */
    private function pdo(array $script, PDOStatement|\Throwable|false|null $queryResult = null): PDO
    {
        $this->preparedSql = [];
        $this->queriedSql = [];
        $this->operations = [];
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$script): PDOStatement {
            $this->preparedSql[] = $sql;
            $next = array_shift($script);
            if ($next === null) {
                throw new \LogicException('The prepare script ran out: ' . $sql);
            }
            [$expected, $statement] = $next;
            self::assertStringContainsString($expected, $sql);

            return $statement;
        });
        $pdo->method('query')->willReturnCallback(function (string $sql) use ($queryResult): PDOStatement|false {
            $this->queriedSql[] = $sql;
            self::assertStringContainsString('SELECT RELEASE_LOCK(', $sql, 'only the one release query may be sent to the connection');
            self::assertStringContainsString("CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))", $sql, 'the release names the fallback lock of this database');
            // Both the current aliased read and the old BASE literal are accepted here: RED must prove behaviour,
            // not SQL spelling. The current alias has its own, separately grouped shape test.
            if ($queryResult instanceof \Throwable) {
                throw $queryResult;
            }

            return $queryResult ?? false;
        });

        return $pdo;
    }

    private function pdoLinking(PDOStatement|\Throwable|false $release, ?PDOStatement $lock = null): PDO
    {
        return $this->pdo([
            ['GET_LOCK', $lock ?? $this->lock()],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => null]])],
            ['FOR UPDATE', $this->lockingRead([['fallback_language_id' => null]])],
            ['UPDATE maa_language_core_languages SET fallback_language_id', $this->write(rowCount: 1)],
        ], $release);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function statement(
        string $label,
        array $rows = [],
        int $rowCount = 0,
        bool $closeResult = true,
        ?\Throwable $closeFailure = null,
        ?\Throwable $executeFailure = null,
        ?\Throwable $fetchFailure = null,
        string $errorCode = '00000',
    ): PDOStatement {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturnCallback(function () use ($label, $executeFailure): bool {
            $this->operations[] = $label . ':execute';
            if ($executeFailure !== null) {
                throw $executeFailure;
            }

            return true;
        });
        $statement->method('fetch')->willReturnCallback(function () use ($label, &$rows, $fetchFailure): array|false {
            $this->operations[] = $label . ':fetch';
            if ($fetchFailure !== null) {
                throw $fetchFailure;
            }

            return array_shift($rows) ?? false;
        });
        $statement->method('rowCount')->willReturnCallback(function () use ($label, $rowCount): int {
            $this->operations[] = $label . ':rowCount';

            return $rowCount;
        });
        $statement->method('errorCode')->willReturn($errorCode);
        $statement->method('errorInfo')->willReturn(['00000', null, null]);
        $statement->method('closeCursor')->willReturnCallback(function () use ($label, $closeResult, $closeFailure): bool {
            $this->operations[] = $label . ':close';
            if ($closeFailure !== null) {
                throw $closeFailure;
            }

            return $closeResult;
        });

        return $statement;
    }

    private function lock(mixed $acquired = 1, bool $closeResult = true, ?\Throwable $closeFailure = null, ?\Throwable $executeFailure = null, ?\Throwable $fetchFailure = null): PDOStatement
    {
        return $this->statement('GET_LOCK', [['acquired' => $acquired]], 0, $closeResult, $closeFailure, $executeFailure, $fetchFailure);
    }

    private function lockNoRow(): PDOStatement
    {
        return $this->statement('GET_LOCK');
    }

    private function release(mixed $released, bool $closeResult = true, ?\Throwable $closeFailure = null, ?\Throwable $fetchFailure = null): PDOStatement
    {
        return $this->statement('RELEASE_LOCK', [['released' => $released]], 0, $closeResult, $closeFailure, null, $fetchFailure);
    }

    private function releaseNoRow(string $errorCode = '00000'): PDOStatement
    {
        return $this->statement('RELEASE_LOCK', [], 0, true, null, null, null, $errorCode);
    }

    /** @param list<array<string, mixed>> $rows */
    private function lockingRead(array $rows, ?\Throwable $executeFailure = null, ?\Throwable $fetchFailure = null, bool $closeResult = true): PDOStatement
    {
        return $this->statement('FOR_UPDATE', $rows, 0, $closeResult, null, $executeFailure, $fetchFailure);
    }

    private function write(int $rowCount = 1, ?\Throwable $executeFailure = null, bool $closeResult = true): PDOStatement
    {
        return $this->statement('UPDATE', [], $rowCount, $closeResult, null, $executeFailure);
    }

    /** @return list<string> */
    private function lockPrepares(): array
    {
        return array_values(array_filter($this->preparedSql, static fn(string $sql): bool => str_contains($sql, 'SELECT GET_LOCK(')));
    }

    /** @return list<string> */
    private function writePrepares(): array
    {
        return array_values(array_filter($this->preparedSql, static fn(string $sql): bool => str_contains($sql, 'UPDATE maa_language_core_languages SET fallback_language_id')));
    }

    /** @return list<string> */
    private function releaseQueries(): array
    {
        return array_map(static fn(string $sql): string => 'RELEASE_LOCK', array_values(array_filter($this->queriedSql, $this->isRelease(...))));
    }

    /** @return list<string> */
    private function operationsFor(string $label): array
    {
        return array_values(array_filter($this->operations, static fn(string $operation): bool => str_starts_with($operation, $label . ':')));
    }

    private function assertNoWrite(): void
    {
        self::assertSame([], $this->operationsFor('UPDATE'), 'no write was attempted');
        self::assertSame([], array_filter($this->preparedSql, static fn(string $sql): bool => str_contains($sql, 'UPDATE maa_language_core_languages')));
    }

    private function isRelease(string $sql): bool
    {
        return str_contains($sql, 'RELEASE_LOCK');
    }
}
