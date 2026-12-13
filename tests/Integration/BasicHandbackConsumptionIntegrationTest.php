<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use PDO;
use Pdo\Mysql;

/**
 * How a Host of BASIC use decides, with the current public API only, what a failed matched update left behind. The
 * rule is the one the Package Reference documents ("Consuming the handback of Basic use"): read `lastAttemptSettlement()`
 * before the call and after it; a NEW receipt is the current operation's, an unchanged one is stale history (a refusal
 * before any attempt does not replace it) and proves nothing; `isRetired()` true means stop; `false` is never clearance.
 */
final class BasicHandbackConsumptionIntegrationTest extends MariaDbTestCase
{
    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new RetainedRootGuard();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->ownsSchema() && !$this->guard->cleanupPermitted()) {
            return;
        }

        parent::tearDown();
    }

    /** The documented decision (the consuming Host's code, not a package API). */
    private static function decide(?MatchedMutationSettlementDTO $before, ?MatchedMutationSettlementDTO $after, bool $retired): string
    {
        if ($retired) {
            return 'stop-and-reconcile';
        }
        if ($after === null || $after === $before) {
            return 'unproven';
        }

        return $after->disposition === MatchedMutationDispositionEnum::IdleConfirmed ? 'confirmed-idle' : 'stop-and-reconcile';
    }

    public function test_a_successful_basic_update_produces_a_new_confirmed_idle_receipt(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->workload();
        $gate = LanguageCoreMatchedMutations::for($pdo);

        $before = $gate->lastAttemptSettlement();
        self::assertTrue((new PdoLanguageRepository($pdo))->updateName($id, 'Renamed'));

        self::assertNotSame($before, $gate->lastAttemptSettlement(), 'the call produced its own receipt');
        self::assertSame('confirmed-idle', self::decide($before, $gate->lastAttemptSettlement(), $gate->isRetired()));
    }

    public function test_an_admission_refusal_leaves_the_previous_receipt_as_stale_history_and_proves_nothing(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->workload();
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $repository = new PdoLanguageRepository($pdo);
        self::assertTrue($repository->updateName($id, 'First'));
        $before = $gate->lastAttemptSettlement();
        self::assertNotNull($before);

        $pdo->beginTransaction();
        try {
            $repository->updateName($id, 'Second');
            self::fail('A raw caller-owned transaction is refused.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame($before, $gate->lastAttemptSettlement(), 'a refusal before any attempt does not replace the earlier receipt');
            self::assertSame('unproven', self::decide($before, $gate->lastAttemptSettlement(), $gate->isRetired()), 'the stale confirmed receipt must not be read as the current handback');
            self::assertTrue($pdo->inTransaction(), 'the raw transaction was not touched: it is still the caller\'s to end');
        }
        $pdo->rollBack();
        self::assertSame('First', IntegrationDatabase::scalar($this->pdo, 'SELECT name FROM maa_language_core_languages WHERE id = ' . $id), 'nothing was written by the refused call');
    }

    public function test_a_failed_attempt_produces_a_new_receipt_that_decides_between_confirmed_idle_and_stop(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $holder = IntegrationDatabase::another();
        $holder->beginTransaction();
        IntegrationDatabase::rows($holder, 'SELECT * FROM maa_language_core_languages WHERE id = ' . $id . ' FOR UPDATE');
        $pdo = $this->workload();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $gate = LanguageCoreMatchedMutations::for($pdo);

        $before = $gate->lastAttemptSettlement();
        try {
            (new PdoLanguageRepository($pdo))->updateName($id, 'Blocked');
            self::fail('The competing row lock must make the update fail.');
        } catch (\PDOException) {
            // The genuine first failure of the attempt.
        } finally {
            $holder->rollBack();
        }

        $after = $gate->lastAttemptSettlement();
        self::assertNotNull($after);
        self::assertNotSame($before, $after, 'a failed attempt that ran has its own receipt');
        $decision = self::decide($before, $after, $gate->isRetired());
        self::assertContains($decision, ['confirmed-idle', 'stop-and-reconcile']);
        self::assertSame($after->disposition === MatchedMutationDispositionEnum::IdleConfirmed && !$gate->isRetired() ? 'confirmed-idle' : 'stop-and-reconcile', $decision);
        if ($decision === 'stop-and-reconcile') {
            $this->guard->noteHandback(false);
        }
    }

    public function test_a_connection_stopped_outside_an_attempt_is_a_stop_even_though_no_new_receipt_exists(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->workload();
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $owner = $gate->owner();
        $before = $gate->lastAttemptSettlement();
        $failure = new \RuntimeException('trusted Host work failed');

        try {
            $owner->newTransaction()->run(static function () use ($owner, $failure): void {
                $owner->scope(static function (PdoMatchedMutationOwner $scope) use ($failure): void {
                    $scope->hostWork(static function () use ($failure): never {
                        throw $failure;
                    });
                });
            });
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        $this->guard->noteHandback(false);

        self::assertTrue($gate->isRetired());
        self::assertSame('stop-and-reconcile', self::decide($before, $gate->lastAttemptSettlement(), $gate->isRetired()), 'a retired owner is a stop, whatever the receipts say');
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT is_active FROM maa_language_core_languages WHERE id = ' . $id), 'nothing was written');
    }

    public function test_without_any_receipt_or_retirement_the_handback_is_unproven_and_not_assumed_clear(): void
    {
        self::assertSame('unproven', self::decide(null, null, false));
    }

    private function workload(): PDO
    {
        $pdo = new PDO(
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Mysql::ATTR_MULTI_STATEMENTS => false],
        );
        $this->guard->register($pdo);

        return $pdo;
    }
}
