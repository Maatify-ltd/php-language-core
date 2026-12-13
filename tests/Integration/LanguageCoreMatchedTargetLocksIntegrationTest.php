<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;
use PDOException;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;

/**
 * What the matched-target proof locks, with two real connections, inside the Host's root. An existing target keeps only
 * its row locked until the root ends; a missing target is settled by the persistence lookup and its savepoint undo, so
 * (unlike the former update-then-read order) it holds no gap lock and sends no UPDATE. The Package Reference documents
 * this, so the behaviour is asserted here rather than assumed.
 */
final class LanguageCoreMatchedTargetLocksIntegrationTest extends MariaDbTestCase
{
    private const EXISTING_ID = 9701;
    private const MISSING_ID = 9709000;
    private const INSERTED_ID = 9709001;
    private const OTHER_EXISTING_ID = 9702;

    private PDO $setup;
    private PDO $transactional;
    private PDO $competitor;
    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setup = $this->pdo;
        $this->removeFixture();
        $this->setup->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . self::EXISTING_ID . ", 'ZX Lock A', 'zxl', 1), (" . self::OTHER_EXISTING_ID . ", 'ZX Lock B', 'zxm', 1)");
        $this->transactional = $this->connection();
        $this->guard = new RetainedRootGuard();
        $this->guard->register($this->transactional);
        $this->transactional->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->competitor = $this->connection();
        $this->competitor->exec('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        // The root's authentic receipt decides (no raw rollback, no `inTransaction()` evidence): after an unconfirmed
        // handback the workload session is ended and confirmed gone before any destructive cleanup, else it is skipped.
        if (isset($this->guard) && !$this->guard->cleanupPermitted()) {
            return;
        }
        if (isset($this->setup)) {
            $this->removeFixture();
        }

        parent::tearDown();
    }

    public function test_a_missing_target_is_settled_without_holding_the_gap_inside_the_root(): void
    {
        $this->inRoot(function (): void {
            self::assertFalse((new PdoLanguageRepository($this->transactional))->updateName(self::MISSING_ID, 'Nobody'));
            // The persistence lookup undoes its own savepoint on a missing target and sends no UPDATE: no gap stays locked, a later insert is a legitimate new row.
            self::assertNull($this->insertOnCompetitor(), 'a missing target no longer holds the gap until the root ends');
        });
    }

    public function test_an_existing_unchanged_target_locks_only_its_row_not_the_gap(): void
    {
        $this->inRoot(function (): void {
            self::assertTrue((new PdoLanguageRepository($this->transactional))->updateName(self::EXISTING_ID, 'ZX Lock A'));
            self::assertNull($this->insertOnCompetitor(), 'a new row far from the locked one is not blocked');
            self::assertSame(1205, $this->updateOnCompetitor(self::EXISTING_ID), 'the matched row itself stays locked');
            self::assertNull($this->updateOnCompetitor(self::OTHER_EXISTING_ID), 'a different existing row is not locked');
        });
    }

    /** The Host's retained root: its receipt is recorded on return and on throw, and a normal run must have handed the connection back committed. */
    private function inRoot(callable $work): void
    {
        $root = LanguageCoreMatchedMutations::for($this->transactional)->owner()->newTransaction();
        $this->guard->run($root, $work);

        $receipt = $root->settlement();
        self::assertSame(TransactionAttemptHostActionEnum::None, $receipt?->hostAction, 'the root must hand the connection back');
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $receipt->transactionOutcome);
    }

    /** @return int|null the driver error code, or null when the statement succeeded */
    private function insertOnCompetitor(): ?int
    {
        try {
            $this->competitor->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . self::INSERTED_ID . ", 'ZX Lock C', 'zxn', 1)");
            $this->competitor->exec('DELETE FROM maa_language_core_languages WHERE id = ' . self::INSERTED_ID);

            return null;
        } catch (PDOException $e) {
            return IntegrationDatabase::driverCode($e);
        }
    }

    private function updateOnCompetitor(int $id): ?int
    {
        try {
            $this->competitor->exec("UPDATE maa_language_core_languages SET name = 'Changed' WHERE id = " . $id);

            return null;
        } catch (PDOException $e) {
            return IntegrationDatabase::driverCode($e);
        }
    }

    private function connection(): PDO
    {
        return IntegrationDatabase::another();
    }

    private function removeFixture(): void
    {
        $this->setup->exec('DELETE FROM maa_language_core_languages WHERE id IN (' . self::EXISTING_ID . ', ' . self::OTHER_EXISTING_ID . ', ' . self::INSERTED_ID . ") OR code IN ('zxl', 'zxm', 'zxn')");
    }
}
