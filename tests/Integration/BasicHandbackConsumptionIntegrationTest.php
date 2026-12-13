<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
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
        // Conservative policy for every workload and holder of this class, success or failure: disposed of and confirmed gone
        // before the destructive cleanup, else the cleanup is skipped (left to the disposable-instance orchestration).
        $this->guard->requireEndEvidence();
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

    /** Native: a duplicate code. The attempt has its own receipt with a confirmed idle end, the owner is live, the PDO is reusable. */
    public function test_a_duplicate_code_gives_a_new_confirmed_idle_receipt_and_the_connection_is_reused(): void
    {
        $this->addLanguage('First', 'aa');
        $second = $this->addLanguage('Second', 'bb');
        $pdo = $this->workload();
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $repository = new PdoLanguageRepository($pdo);
        $before = $gate->lastAttemptSettlement();

        try {
            $repository->updateCode($second, 'aa');
            self::fail('A taken code is a duplicate.');
        } catch (LanguageAlreadyExistsException) {
            // The verified duplicate of this attempt.
        }

        self::assertNotNull($gate->lastAttemptSettlement());
        self::assertNotSame($before, $gate->lastAttemptSettlement(), 'the attempt that ran has its own receipt');
        self::assertSame('confirmed-idle', self::decide($before, $gate->lastAttemptSettlement(), $gate->isRetired()));
        self::assertTrue($repository->updateCode($second, 'cc'), 'only after that decision is the connection reused');
    }

    /**
     * Native: a failed fallback write. The package performs its qualified cleanup (a new receipt exists, with a confirmed idle
     * end) and retires the owner: retirement wins over that receipt, the connection goes to the real owner for disposal.
     */
    public function test_a_retired_owner_is_a_stop_even_when_the_failed_attempt_has_a_confirmed_idle_receipt(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->workload();
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $before = $gate->lastAttemptSettlement();

        try {
            (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle($id, 5000000);
            self::fail('A fallback to a missing language fails.');
        } catch (\PDOException) {
            // The genuine first failure of the attempt.
        }

        $after = $gate->lastAttemptSettlement();
        self::assertNotNull($after, 'the failed attempt that ran has its own receipt');
        self::assertNotSame($before, $after);
        self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $after->disposition, 'the child attempt itself ended confirmed idle');
        self::assertTrue($gate->isRetired(), 'the composite stop retired the owner');
        self::assertSame('stop-and-reconcile', self::decide($before, $after, $gate->isRetired()), 'retirement wins over the child receipt');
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
