<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Failure provenance, settlement and retirement of the matched updates on the real database (DEC-014): the genuine
 * first failure, the persistence exception as the previous cause only when its source evidence says so, a duplicate
 * code only when verified, and a stopped connection that nothing releases, rolls back, probes or reuses.
 */
final class MatchedMutationFailureIntegrationTest extends MariaDbTestCase
{
    private const LOCK = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";

    /** @return iterable<string, array{int}> */
    public static function modes(): iterable
    {
        yield 'exception' => [PDO::ERRMODE_EXCEPTION];
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('modes')]
    public function test_a_duplicate_code_is_reported_only_from_the_verified_evidence_and_leaves_the_connection_usable(int $mode): void
    {
        $this->addLanguage('First', 'aa');
        $second = $this->addLanguage('Second', 'bb');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        $failure = $this->capture(static fn(): bool => $repository->updateCode($second, 'aa'), LanguageAlreadyExistsException::class);

        $cause = $failure->getPrevious();
        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $cause, 'the genuine first PDOException is the cause');
            self::assertSame(1062, IntegrationDatabase::driverCode($cause));
        } else {
            self::assertInstanceOf(MatchedMutationExecutionException::class, $cause, 'the persistence exception is the cause; no PDOException is invented');
        }
        $gate = LanguageCoreMatchedMutations::for($pdo);
        self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $gate->lastAttemptSettlement()?->disposition);
        self::assertTrue($gate->lastFailureEvidence()?->verifiedTargetExecuteDuplicate, 'the library verified the duplicate of the intended UPDATE');
        self::assertFalse($gate->isRetired());
        self::assertSame('bb', IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $second));
        self::assertTrue($repository->updateCode($second, 'cc'), 'the connection is usable after the confirmed rollback');
        self::assertNull($gate->lastFailureEvidence(), 'a later completed attempt replaces the historical failure evidence');
    }

    public function test_a_same_class_throwable_of_a_host_warning_handler_escapes_unchanged_and_is_not_a_duplicate(): void
    {
        $this->addLanguage('First', 'aa');
        $second = $this->addLanguage('Second', 'bb');
        $pdo = $this->connection(PDO::ERRMODE_WARNING);
        $repository = new PdoLanguageRepository($pdo);
        $external = new MatchedMutationExecutionException('raised by the Host warning handler', MatchedMutationFailureStageEnum::Update);

        set_error_handler(static function () use ($external): never {
            throw $external;
        }, E_WARNING);
        try {
            $repository->updateCode($second, 'aa');
            self::fail('The handler\'s throwable must escape.');
        } catch (\Throwable $caught) {
            self::assertSame($external, $caught, 'neither translated to the package failure nor reclassified as a duplicate');
        } finally {
            restore_error_handler();
        }

        $evidence = LanguageCoreMatchedMutations::for($pdo)->lastFailureEvidence();
        self::assertSame(MatchedMutationFailureSourceEnum::ExternalCallThrew, $evidence?->source);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    #[DataProvider('modes')]
    public function test_a_library_or_driver_returned_failure_becomes_the_package_failure_with_the_real_cause(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        // A foreign-key failure of the fallback write: neither a duplicate nor missing.
        $failure = $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, 5000000), $mode === PDO::ERRMODE_EXCEPTION ? PDOException::class : LanguageStorageException::class);

        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $failure);
            self::assertSame(1452, IntegrationDatabase::driverCode($failure), 'the genuine first PDOException, never a duplicate code');
        } else {
            self::assertInstanceOf(MatchedMutationExecutionException::class, $failure->getPrevious(), 'the persistence exception is the real cause');
            self::assertContains(LanguageCoreMatchedMutations::for($pdo)->lastFailureEvidence()?->source, [MatchedMutationFailureSourceEnum::DriverReturnedFailure, MatchedMutationFailureSourceEnum::LibraryDetected]);
        }
    }

    #[DataProvider('modes')]
    public function test_a_failed_fallback_write_is_cleaned_up_once_by_the_qualified_cleanup_and_the_connection_is_retired_without_further_sql(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, 5000000), $mode === PDO::ERRMODE_EXCEPTION ? PDOException::class : LanguageStorageException::class);

        $gate = LanguageCoreMatchedMutations::for($pdo);
        self::assertNotNull($gate->lastAttemptSettlement(), 'the receipt reaches the Host');
        self::assertTrue($gate->isRetired(), 'the composite stop retires the connection');
        self::assertSame(1, $this->isFreeLock(), 'the persistence library qualified the cleanup (the update\'s own first failure with a confirmed idle end): the lock was released once');

        // Every later call is refused before any SQL, the pre-reads and the discovery included.
        $before = $this->statementCount($this->pdo);
        foreach ([
            static fn(): mixed => (new PdoLanguageSettingsRepository($pdo))->updateSortOrder(1, 1),
            static fn(): mixed => $repository->getById(1),
            static fn(): mixed => $repository->updateName(1, 'x'),
            static fn(): mixed => $repository->linkFallbackUnlessCycle(1, 2),
        ] as $call) {
            $this->capture($call, InvalidTransactionConfigurationException::class);
        }
        self::assertSame($before + 1, $this->statementCount($this->pdo), 'no statement of the refused calls reached the server (the counter read itself is the one)');
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
    }

    public function test_a_stop_that_did_not_pass_through_the_package_is_seen_before_any_sql(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $owner = $gate->owner();

        $failure = new \RuntimeException('trusted Host work failed');
        $caught = $this->capture(static function () use ($owner, $failure): void {
            $owner->newTransaction()->run(static function () use ($owner, $failure): void {
                $owner->scope(static function (\Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner $scope) use ($failure): void {
                    $scope->hostWork(static function () use ($failure): never {
                        throw $failure;
                    });
                });
            });
        }, \RuntimeException::class);
        self::assertSame($failure, $caught, 'the root rethrows the exact failure');

        self::assertTrue($gate->isRetired(), 'the stop is observed at call time, not from a cached flag');
        $this->capture(static fn(): bool => (new PdoLanguageRepository($pdo))->setActive($id, false), InvalidTransactionConfigurationException::class);
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT is_active FROM maa_language_core_languages WHERE id = ' . $id), 'nothing was written');
    }

    public function test_the_named_lock_is_released_after_every_normal_result(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $c = $this->addLanguage('C', 'c');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);

        self::assertTrue($repository->linkFallbackUnlessCycle($a, $b));
        self::assertSame(1, $this->isFreeLock());
        self::assertTrue($repository->linkFallbackUnlessCycle($b, $c));
        self::assertNull($repository->linkFallbackUnlessCycle($c, $a), 'the cycle is refused');
        self::assertSame(1, $this->isFreeLock());
        self::assertFalse($repository->linkFallbackUnlessCycle(9999999, $a), 'a missing language is decided by the fallback\'s own locking pre-read, without a bound attempt');
        self::assertSame(1, $this->isFreeLock());
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $c), 'nothing was written for the cycle');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function fallbackIsolation(): iterable
    {
        yield 'READ COMMITTED holds no gap' => ['READ COMMITTED', false];
        yield 'REPEATABLE READ holds the gap until the root ends' => ['REPEATABLE READ', true];
    }

    #[DataProvider('fallbackIsolation')]
    public function test_the_fallback_pre_read_of_a_missing_language_is_its_own_locking_read_and_holds_a_gap_only_under_repeatable_read(string $isolation, bool $gapHeld): void
    {
        $a = $this->addLanguage('A', 'a');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $repository = new PdoLanguageRepository($pdo);
        $competitor = IntegrationDatabase::another();
        $competitor->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $missing = 9999999;

        LanguageCoreMatchedMutations::for($pdo)->owner()->newTransaction()->run(function () use ($repository, $a, $missing, $competitor, $gapHeld): void {
            self::assertFalse($repository->linkFallbackUnlessCycle($missing, $a), 'false from the fallback\'s own locking pre-read, without a bound attempt');
            $blocked = false;

            try {
                $competitor->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . $missing . ", 'Gap', 'gp', 1)");
            } catch (PDOException $failure) {
                $blocked = IntegrationDatabase::driverCode($failure) === 1205;
            }
            self::assertSame($gapHeld, $blocked);
        });
    }

    public function test_a_refused_lock_acquisition_stops_the_connection_and_no_update_or_release_follows(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $other = $this->addLanguage('Other', 'ot');
        $holder = IntegrationDatabase::another();
        self::assertSame(1, IntegrationDatabase::integer($holder, 'SELECT GET_LOCK(' . self::LOCK . ', 0)'));
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);

        $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, $other), LanguageStorageException::class);

        self::assertTrue(LanguageCoreMatchedMutations::for($pdo)->isRetired(), 'the failed trusted work stopped the resource');
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $id), 'no UPDATE was sent');
        self::assertSame(1, IntegrationDatabase::integer($holder, 'SELECT RELEASE_LOCK(' . self::LOCK . ')'), 'the holder still owned the lock: nothing of the refused call released it');
    }

    public function test_a_release_that_is_not_affirmative_is_a_failure_not_a_result(): void
    {
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);
        $release = new \ReflectionMethod($repository, 'releaseFallbackLock');

        $this->capture(static fn(): mixed => $release->invoke($repository, self::LOCK), LanguageStorageException::class);
    }

    public function test_the_fallback_link_inside_the_root_is_pending_until_the_commit_and_undone_by_the_rollback(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);
        $owner = LanguageCoreMatchedMutations::for($pdo)->owner();

        $root = $owner->newTransaction();
        $root->run(function () use ($repository, $a, $b): void {
            self::assertTrue($repository->linkFallbackUnlessCycle($a, $b));
            self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a), 'pending inside the root');
            self::assertSame(1, $this->isFreeLock(), 'the lock is released inside the root as soon as the scope ends');
        });
        self::assertNotNull($root->settlement(), 'the retained root hands its current settlement back on return');
        self::assertSame($b, IntegrationDatabase::integer($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a));

        $second = $owner->newTransaction();
        try {
            $second->run(function () use ($repository, $a): void {
                if ($repository->clearFallbackLanguage($a)) {
                    throw new \RuntimeException('rollback');
                }
            });
        } catch (\RuntimeException) {
            self::assertNotNull($second->settlement(), 'and on throw');
            self::assertSame($b, IntegrationDatabase::integer($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a), 'the rollback undid the pending write');
        }
    }

    /**
     * @param callable(): mixed $call
     * @param class-string<\Throwable> $expected
     */
    private function capture(callable $call, string $expected): \Throwable
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $call();
        } catch (\Throwable $failure) {
            self::assertInstanceOf($expected, $failure);

            return $failure;
        } finally {
            restore_error_handler();
        }

        self::fail('Expected ' . $expected);
    }

    /** The server's own count of statements received (a session counter of the observer, so the read adds exactly one). */
    private function statementCount(PDO $observer): int
    {
        $statement = $observer->query("SHOW GLOBAL STATUS LIKE 'Questions'");
        self::assertNotFalse($statement);
        $row = $statement->fetch(PDO::FETCH_NUM);
        self::assertIsArray($row);

        return (int) (is_scalar($row[1]) ? $row[1] : 0);
    }

    private function isFreeLock(): int
    {
        return IntegrationDatabase::integer(IntegrationDatabase::another(), 'SELECT IS_FREE_LOCK(' . self::LOCK . ')');
    }

    private function connection(int $mode): PDO
    {
        return new PDO(
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => $mode, Mysql::ATTR_MULTI_STATEMENTS => false],
        );
    }
}
