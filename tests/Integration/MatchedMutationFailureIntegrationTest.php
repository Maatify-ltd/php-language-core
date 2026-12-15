<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoMatchedUpdate;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Failure provenance, settlement and retirement of the matched updates on the real database: shared
 * `maatify/php-persistence` execution exceptions propagate directly (no package wrapper), the genuine first failure
 * is preserved, a duplicate code is raised only when verified, and a stopped connection that nothing releases, rolls
 * back, probes or reuses.
 */
final class MatchedMutationFailureIntegrationTest extends MariaDbTestCase
{
    private const LOCK = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";

    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        // Before the parent setup: a throw after it claimed schema ownership must still find an initialized guard.
        $this->guard = new RetainedRootGuard();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        // This class stops and retires workload connections on purpose and keeps holders and competitors with locks. Every
        // workload session is therefore disposed of and its end affirmatively confirmed before the destructive inherited
        // teardown; if that cannot be confirmed the cleanup is skipped (the disposable instance is left to the orchestration).
        $this->guard->requireEndEvidence();
        if ($this->ownsSchema() && !$this->guard->cleanupPermitted()) {
            return;
        }

        parent::tearDown();
    }

    /** Accounts for a workload connection of this test (holders and competitors included). */
    private function registered(PDO $workload): PDO
    {
        $this->guard->register($workload);

        return $workload;
    }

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

        /** @var LanguageAlreadyExistsException $failure */
        $failure = $this->capture(static fn(): bool => $repository->updateCode($second, 'aa'), LanguageAlreadyExistsException::class);

        // Outward contract: category, status, code, safety, retryability.
        self::assertSame('CONFLICT', $failure->getCategory()->getValue(), 'duplicate code is CONFLICT');
        self::assertSame(409, $failure->getHttpStatus(), 'duplicate code is 409');
        self::assertSame('LANGUAGE_ALREADY_EXISTS', $failure->getErrorCode()->getValue());
        self::assertTrue($failure->isSafe(), 'duplicate code is safe to surface to the caller');
        self::assertFalse($failure->isRetryable(), 'duplicate code is not retryable without changing the input');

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
    public function test_a_library_or_driver_returned_failure_propagates_as_the_direct_failure_with_the_real_cause(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        // A foreign-key failure of the fallback write: neither a duplicate nor missing.
        $failure = $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, 5000000), $mode === PDO::ERRMODE_EXCEPTION ? PDOException::class : MatchedMutationExecutionException::class);

        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $failure);
            self::assertSame(1452, IntegrationDatabase::driverCode($failure), 'the genuine first PDOException, never a duplicate code');
        } else {
            self::assertInstanceOf(MatchedMutationExecutionException::class, $failure, 'the persistence exception is the failure itself; no package wrapper');
            self::assertContains(LanguageCoreMatchedMutations::for($pdo)->lastFailureEvidence()?->source, [MatchedMutationFailureSourceEnum::DriverReturnedFailure, MatchedMutationFailureSourceEnum::LibraryDetected]);
        }
    }

    #[DataProvider('modes')]
    public function test_a_failed_fallback_write_is_cleaned_up_once_by_the_qualified_cleanup_and_the_connection_is_retired_without_further_sql(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, 5000000), $mode === PDO::ERRMODE_EXCEPTION ? PDOException::class : MatchedMutationExecutionException::class);

        $gate = LanguageCoreMatchedMutations::for($pdo);
        self::assertNotNull($gate->lastAttemptSettlement(), 'the receipt reaches the Host');
        self::assertTrue($gate->isRetired(), 'the composite stop retires the connection');
        self::assertSame(1, $this->isFreeLock(), 'the persistence library qualified the cleanup (the update\'s own first failure with a confirmed idle end): the lock was released once');

        // Every later call is refused before any SQL, the pre-reads and the discovery included.
        $first = $this->statementKinds();
        $before = $this->statementKinds();
        $footprint = self::delta($first, $before);
        foreach ([
            static fn(): mixed => (new PdoLanguageRepository($pdo))->setActive(1, true),
            static fn(): mixed => $repository->getById(1),
            static fn(): mixed => $repository->getByCode('tg'),
            static fn(): mixed => $repository->getByCodeForUpdate('tg'),
            static fn(): mixed => (new PdoLanguageSettingsRepository($pdo))->getByLanguageCode('tg'),
            static fn(): mixed => (new PdoLanguageSettingsRepository($pdo))->getByLanguageCode(''),
            static fn(): mixed => $repository->updateName(1, 'x'),
            static fn(): mixed => $repository->linkFallbackUnlessCycle(1, 2),
        ] as $call) {
            $this->capture($call, InvalidTransactionConfigurationException::class);
        }
        self::assertSame($footprint, self::delta($before, $this->statementKinds()), 'no statement of any kind of the refused calls reached the server (the observer\'s own status read aside)');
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
        $competitor = $this->registered(IntegrationDatabase::another());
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

    public function test_a_foreign_owner_cannot_make_a_gate_read_or_cache_another_connections_database(): void
    {
        $this->addLanguage('Target', 'tg');
        $pdoA = $this->connection(PDO::ERRMODE_EXCEPTION);
        $pdoB = $this->connection(PDO::ERRMODE_EXCEPTION);
        $pdoB->exec('USE information_schema');
        $gateA = LanguageCoreMatchedMutations::for($pdoA);
        $ownerB = LanguageCoreMatchedMutations::for($pdoB)->owner();
        $table = ['maa_language_core_language_settings', 'language_id', ['sort_order']];

        // Before the schema is known: refused, nothing read, nothing cached.
        $ownerB->scope(function () use ($gateA, $ownerB): bool {
            $this->capture(static function () use ($gateA, $ownerB): void {
                $gateA->adoptSchema($ownerB);
            }, InvalidTransactionConfigurationException::class);

            return true;
        });
        self::assertFalse($gateA->hasSchema());

        // The same owner still adopts, and reuse stays functional.
        $gateA->owner()->scope(static function (\Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner $scope) use ($gateA): bool {
            $gateA->adoptSchema($scope);

            return true;
        });
        $schema = $gateA->plan(...$table)->schema;
        self::assertNotSame('information_schema', $schema);

        // Once initialized: a foreign scope is refused as well and the plans do not change.
        $ownerB->scope(function () use ($gateA, $ownerB): bool {
            $this->capture(static function () use ($gateA, $ownerB): void {
                $gateA->adoptSchema($ownerB);
            }, InvalidTransactionConfigurationException::class);

            return true;
        });
        self::assertSame($schema, $gateA->plan(...$table)->schema);
    }

    /** @return iterable<string, array{int}> */
    public static function nonExceptionModes(): iterable
    {
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('nonExceptionModes')]
    public function test_updateCode_propagates_a_non_duplicate_library_or_driver_failure_unchanged_with_the_real_cause(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $holder = $this->registered(IntegrationDatabase::another());
        $holder->beginTransaction();
        IntegrationDatabase::rows($holder, 'SELECT * FROM maa_language_core_languages WHERE id = ' . $id . ' FOR UPDATE');
        $pdo = $this->connection($mode);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $repository = new PdoLanguageRepository($pdo);

        try {
            $failure = $this->capture(static fn(): bool => $repository->updateCode($id, 'zz'), MatchedMutationExecutionException::class);
        } finally {
            $holder->rollBack();
        }

        self::assertNotInstanceOf(LanguageAlreadyExistsException::class, $failure);
        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure, 'the persistence exception is the failure itself; no package wrapper');
        $evidence = LanguageCoreMatchedMutations::for($pdo)->lastFailureEvidence();
        self::assertContains($evidence?->source, [MatchedMutationFailureSourceEnum::DriverReturnedFailure, MatchedMutationFailureSourceEnum::LibraryDetected]);
        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO::class, $evidence);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    public function test_a_same_class_external_throwable_from_a_warning_handler_escapes_unchanged_from_the_matched_update(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $holder = $this->registered(IntegrationDatabase::another());
        $holder->beginTransaction();
        IntegrationDatabase::rows($holder, 'SELECT * FROM maa_language_core_languages WHERE id = ' . $id . ' FOR UPDATE');
        $pdo = $this->connection(PDO::ERRMODE_WARNING);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $repository = new PdoLanguageRepository($pdo);
        $external = new MatchedMutationExecutionException('raised by the Host warning handler', MatchedMutationFailureStageEnum::Update);

        set_error_handler(static function () use ($external): never {
            throw $external;
        }, E_WARNING);
        try {
            $repository->updateName($id, 'Renamed');
            self::fail('The handler\'s throwable must escape.');
        } catch (\Throwable $caught) {
            self::assertSame($external, $caught, 'an external Throwable is never wrapped by the matched update');
        } finally {
            restore_error_handler();
            $holder->rollBack();
        }

        self::assertSame(MatchedMutationFailureSourceEnum::ExternalCallThrew, LanguageCoreMatchedMutations::for($pdo)->lastFailureEvidence()?->source);
    }

    public function test_is_own_failure_checks_exact_instance_identity_not_class_or_evidence(): void
    {
        // F27-03: source-level predicate witness — positive exact own + verified evidence, negative same-type distinct
        // instance (even when evidence says verified), and own but unverified (non-duplicate failure).
        $this->addLanguage('Alpha', 'aa');
        $second = $this->addLanguage('Beta', 'bb');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $writable = ['name', 'code', 'is_active', 'fallback_language_id'];

        // Positive: exact own instance + verified evidence (duplicate key UPDATE).
        $op = PdoMatchedUpdate::operation();
        try {
            $op->execute($pdo, 'maa_language_core_languages', 'id', $writable, $second, ['code' => 'aa']);
            self::fail('Expected duplicate-key failure.');
        } catch (\Throwable $first) {
            self::assertTrue($op->isOwnFailure($first), 'exact own first failure is own');
            self::assertTrue($op->isVerifiedDuplicate($first), 'duplicate key failure with verified evidence is a verified duplicate');

            // Negative same-type distinct instance: even with verified duplicate evidence on the operation,
            // a different object of the same class is not own.
            $other = new PDOException('different instance of PDOException');
            self::assertFalse($op->isOwnFailure($other), 'same-type but different instance is not own');
            self::assertFalse($op->isVerifiedDuplicate($other), 'different instance is not a verified duplicate even when evidence is verified');
        }

        // Own but unverified: a lock-timeout failure is recorded as own but is not a verified duplicate.
        $holder = $this->registered(IntegrationDatabase::another());
        $holder->beginTransaction();
        IntegrationDatabase::rows($holder, 'SELECT * FROM maa_language_core_languages WHERE id = ' . $second . ' FOR UPDATE');
        $pdo2 = $this->connection(PDO::ERRMODE_WARNING);
        $pdo2->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $opB = PdoMatchedUpdate::operation();
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $opB->execute($pdo2, 'maa_language_core_languages', 'id', $writable, $second, ['code' => 'cc']);
            self::fail('Expected lock-timeout failure.');
        } catch (\Throwable $lockFailure) {
            self::assertTrue($opB->isOwnFailure($lockFailure), 'own lock-timeout failure is own');
            self::assertFalse($opB->isVerifiedDuplicate($lockFailure), 'own but unverified (lock timeout) is not a verified duplicate');
        } finally {
            restore_error_handler();
            $holder->rollBack();
        }
    }

    public function test_create_and_upsert_on_a_stopped_connection_are_refused_before_any_statement_and_leave_the_data_unchanged(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $owner = $gate->owner();
        $failure = new \RuntimeException('trusted Host work failed');
        $this->capture(static function () use ($owner, $failure): void {
            $owner->newTransaction()->run(static function () use ($owner, $failure): void {
                $owner->scope(static function (\Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner $scope) use ($failure): void {
                    $scope->hostWork(static function () use ($failure): never {
                        throw $failure;
                    });
                });
            });
        }, \RuntimeException::class);
        self::assertTrue($gate->isRetired());

        // Two reads of the observer alone give its own per-kind footprint; the refused calls must add nothing to it.
        $first = $this->statementKinds();
        $before = $this->statementKinds();
        $footprint = self::delta($first, $before);
        $this->capture(static fn(): int => (new PdoLanguageRepository($pdo))->create('New', 'nw', true, null), InvalidTransactionConfigurationException::class);
        $this->capture(static fn(): bool => (new PdoLanguageSettingsRepository($pdo))->upsert($id, \Maatify\LanguageCore\Enum\TextDirectionEnum::Rtl, 'x'), InvalidTransactionConfigurationException::class);
        // The Basic factory's creation is refused by the retirement fence before any transaction control: no BEGIN, statement or rollback.
        $this->capture(static fn(): int => \Maatify\LanguageCore\Management\Service\LanguageManagementService::fromPdo($pdo)->createLanguage(new \Maatify\LanguageCore\Management\Command\CreateLanguageCommand('New', 'nw', \Maatify\LanguageCore\Enum\TextDirectionEnum::Ltr)), InvalidTransactionConfigurationException::class);
        self::assertSame($footprint, self::delta($before, $this->statementKinds()), 'no statement of any kind reached the server (the observer\'s own status read aside)');
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
    }

    public function test_a_refused_call_does_not_replace_the_historical_evidence_of_the_last_attempt_that_ran(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $languages = new PdoLanguageRepository($pdo);
        $gate = LanguageCoreMatchedMutations::for($pdo);

        self::assertTrue($languages->updateName($id, 'Second'));
        $ran = $gate->lastAttemptSettlement();
        self::assertNotNull($ran);

        $pdo->beginTransaction();
        $this->capture(static fn(): bool => $languages->updateName($id, 'Third'), InvalidTransactionConfigurationException::class);
        $pdo->rollBack();

        self::assertSame($ran, $gate->lastAttemptSettlement(), 'a refusal that never took the connection is not an attempt that ran');
    }

    public function test_a_refused_lock_acquisition_stops_the_connection_and_no_update_or_release_follows(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $other = $this->addLanguage('Other', 'ot');
        $holder = $this->registered(IntegrationDatabase::another());
        self::assertSame(1, IntegrationDatabase::integer($holder, 'SELECT GET_LOCK(' . self::LOCK . ', 0)'));
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);

        $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, $other), LanguageStorageException::class);

        self::assertTrue(LanguageCoreMatchedMutations::for($pdo)->isRetired(), 'the failed trusted work stopped the resource');
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $id), 'no UPDATE was sent');
        self::assertSame(1, IntegrationDatabase::integer($holder, 'SELECT RELEASE_LOCK(' . self::LOCK . ')'), 'the holder still owned the lock: nothing of the refused call released it');
    }

    #[DataProvider('modes')]
    public function test_a_session_lost_before_the_fallback_runs_is_an_admission_failure_in_every_mode_and_retires_the_connection(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $other = $this->addLanguage('Other', 'ot');
        $pdo = $this->connection($mode);
        $thread = IntegrationDatabase::integer($pdo, 'SELECT CONNECTION_ID()');
        try {
            $this->pdo->exec('KILL ' . $thread);
        } catch (PDOException $unknown) {
            self::assertSame(1094, $unknown->errorInfo[1] ?? null);
        }
        $repository = new PdoLanguageRepository($pdo);

        $failure = $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, $other), \Throwable::class);
        self::assertTrue($failure instanceof PDOException || $failure instanceof MatchedMutationExecutionException || $failure instanceof TransactionExecutionException, 'an admission failure, never a result');

        self::assertTrue(LanguageCoreMatchedMutations::for($pdo)->isRetired(), 'a connection lost before admission stops the resource (this is admission, not evidence of an acquisition, fetch or close failure; those are covered by the helper and release witnesses)');
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $id), 'no UPDATE could be sent');
    }

    public function test_helper_level_a_failed_release_after_a_natural_result_is_a_failure_of_the_scope_and_retires_the_connection(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);
        $acquire = new \ReflectionMethod($repository, 'acquireFallbackLock');
        $release = new \ReflectionMethod($repository, 'releaseFallbackLock');
        $owner = LanguageCoreMatchedMutations::for($pdo)->owner();

        // The natural result (a cycle or a missing language, decided by the trusted reads) is followed by a release that
        // is the second one of one acquisition: not affirmative, so the scope fails instead of returning the result.
        $failure = $this->capture(static function () use ($owner, $acquire, $release, $repository): mixed {
            return $owner->scope(static function (\Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner $scope) use ($acquire, $release, $repository): ?bool {
                $scope->hostWork(static fn(): bool => null === $acquire->invoke($repository, self::LOCK));
                $scope->hostWork(static fn(): bool => null === $release->invoke($repository, self::LOCK));
                $scope->hostWork(static fn(): bool => null === $release->invoke($repository, self::LOCK));

                return null;
            });
        }, LanguageStorageException::class);

        self::assertInstanceOf(LanguageStorageException::class, $failure);
        self::assertTrue(LanguageCoreMatchedMutations::for($pdo)->isRetired());
        self::assertSame(1, $this->isFreeLock());
        $this->capture(static fn(): bool => $repository->updateName($id, 'x'), InvalidTransactionConfigurationException::class);
    }

    public function test_the_first_failure_of_the_update_is_kept_when_the_qualified_cleanup_fails_as_well(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);
        $release = new \ReflectionMethod($repository, 'releaseFallbackLock');
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $owner = $gate->owner();
        $operation = PdoMatchedUpdate::operation();
        $primary = null;
        $cleanupCalls = 0;
        $secondary = null;

        $thrown = $this->capture(static function () use ($owner, $gate, $operation, $release, $repository, $id, $pdo, &$primary, &$cleanupCalls, &$secondary): mixed {
            return $owner->scope(static function (\Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner $scope) use ($gate, $operation, $release, $repository, $id, $pdo, &$primary, &$cleanupCalls, &$secondary): bool {
                $gate->adoptSchema($scope);
                $plan = $gate->plan('maa_language_core_languages', 'id', ['name', 'code', 'is_active', 'fallback_language_id']);
                try {
                    // Foreign key failure: the update's own first failure. The named lock was never taken, so the qualified
                    // cleanup (a release) is not affirmative and fails as the secondary failure.
                    return $operation->run($pdo, $scope, $plan, $id, ['fallback_language_id' => 5000000]);
                } catch (\Throwable $first) {
                    $primary = $first;
                    self::assertTrue($operation->isOwnFailure($first));
                    $scope->stopAfterCompositeFailure($first, static function () use ($release, $repository, &$cleanupCalls, &$secondary): mixed {
                        ++$cleanupCalls;
                        try {
                            return $release->invoke($repository, self::LOCK);
                        } catch (\Throwable $cleanupFailure) {
                            $secondary = $cleanupFailure;

                            throw $cleanupFailure;
                        }
                    });

                    throw $first;
                }
            });
        }, \Throwable::class);

        self::assertSame(1, $cleanupCalls, 'the qualified secondary cleanup actually ran, once');
        self::assertInstanceOf(LanguageStorageException::class, $secondary, 'and it failed for real (a release of a lock this session never took)');
        self::assertNotSame($primary, $secondary);
        self::assertSame($primary, $thrown, 'the update\'s first failure is the one that escapes, not the cleanup failure');
        self::assertTrue($gate->isRetired());
    }

    public function test_a_failed_fallback_update_in_a_subordinate_root_releases_the_lock_once_and_the_root_hands_back_a_reconcile_receipt_for_the_exact_failure(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $thread = IntegrationDatabase::integer($pdo, 'SELECT CONNECTION_ID()');
        $repository = new PdoLanguageRepository($pdo);
        $root = LanguageCoreMatchedMutations::for($pdo)->owner()->newTransaction();

        $failure = $this->capture(static fn(): mixed => $root->run(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, 5000000)), \Throwable::class);

        self::assertSame(1, $this->isFreeLock(), 'the qualified cleanup released the lock once');
        $receipt = $root->failureOf($failure);
        self::assertNotNull($receipt, 'the root receipt belongs to the exact failure that escaped');
        // A requested rollback is not a confirmed end: the composite stop leaves the connection to the Host.
        self::assertSame(TransactionAttemptHostActionEnum::StopAndReconcileConnection, $receipt->hostAction);
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Unknown, $receipt->transactionOutcome);
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $id));

        // The Host's reconciliation: dispose of the session before any independent cleanup.
        $this->pdo->exec('KILL ' . $thread);
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $id));
    }

    public function test_a_lock_wait_failure_of_the_fallbacks_own_read_in_a_root_keeps_the_named_lock_with_the_retired_connection_until_it_is_disposed(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $holder = $this->registered(IntegrationDatabase::another());
        $holder->beginTransaction();
        IntegrationDatabase::rows($holder, 'SELECT * FROM maa_language_core_languages WHERE id = ' . $id . ' FOR UPDATE');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $thread = IntegrationDatabase::integer($pdo, 'SELECT CONNECTION_ID()');
        $repository = new PdoLanguageRepository($pdo);
        $root = LanguageCoreMatchedMutations::for($pdo)->owner()->newTransaction();

        try {
            $this->capture(static fn(): mixed => $root->run(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, $id + 1)), \Throwable::class);
        } finally {
            $holder->rollBack();
        }

        self::assertTrue(LanguageCoreMatchedMutations::for($pdo)->isRetired(), 'the failed trusted read stopped the resource');
        self::assertSame(0, $this->isFreeLock(), 'no cleanup was qualified: the lock stays with the retired connection');
        // Disposal: ending the session (the Host's reconciliation) is what frees the lock.
        $this->pdo->exec('KILL ' . $thread);
        $free = $this->isFreeLockEventually();
        self::assertSame(1, $free, 'disposing of the session frees the lock');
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
        $committed = $root->settlement();
        self::assertSame(TransactionAttemptHostActionEnum::None, $committed?->hostAction, 'the retained root hands the connection back on return');
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $committed->transactionOutcome);
        self::assertSame($b, IntegrationDatabase::integer($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a));

        $second = $owner->newTransaction();
        $sentinel = new \RuntimeException('rollback');
        try {
            $second->run(function () use ($repository, $a, $sentinel): void {
                self::assertTrue($repository->clearFallbackLanguage($a), 'the matched clear must be performed before the sentinel');

                throw $sentinel;
            });
        } catch (\Throwable $caught) {
            self::assertSame($sentinel, $caught, 'exactly the retained sentinel escapes');
        }
        $rolledBack = $second->failureOf($sentinel);
        self::assertSame(TransactionAttemptHostActionEnum::None, $rolledBack?->hostAction);
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::RolledBack, $rolledBack->transactionOutcome, 'the root confirms the rollback');
        self::assertSame($b, IntegrationDatabase::integer($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a), 'the rollback undid the pending write and the original link persists');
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

    /**
     * @param array<string, int> $from
     * @param array<string, int> $to
     *
     * @return array<string, int>
     */
    private static function delta(array $from, array $to): array
    {
        $delta = [];
        foreach ($to as $name => $value) {
            $change = $value - ($from[$name] ?? 0);
            if ($change !== 0) {
                $delta[$name] = $change;
            }
        }

        return $delta;
    }

    /**
     * The server's per-kind statement counters (insert, select, update, begin, commit, rollback, set, ...), without the
     * observer's own SHOW STATUS reads.
     *
     * @return array<string, int>
     */
    private function statementKinds(): array
    {
        $kinds = [];
        foreach (IntegrationDatabase::rows($this->pdo, "SHOW GLOBAL STATUS LIKE 'Com\\_%'") as $row) {
            $name = is_string($row['Variable_name'] ?? null) ? $row['Variable_name'] : '';
            if ($name !== 'Com_show_status' && is_scalar($row['Value'] ?? null)) {
                $kinds[$name] = (int) $row['Value'];
            }
        }

        return $kinds;
    }

    /** The session end is asynchronous on the server: poll briefly for the lock to become free. */
    private function isFreeLockEventually(): int
    {
        $free = $this->isFreeLock();
        for ($attempt = 0; $attempt < 100 && $free !== 1; ++$attempt) {
            usleep(50_000);
            $free = $this->isFreeLock();
        }

        return $free;
    }

    private function isFreeLock(): int
    {
        return IntegrationDatabase::integer(IntegrationDatabase::another(), 'SELECT IS_FREE_LOCK(' . self::LOCK . ')');
    }

    private function connection(int $mode): PDO
    {
        return $this->registered(new PDO(
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => $mode, Mysql::ATTR_MULTI_STATEMENTS => false],
        ));
    }
}
