<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use PDO;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;

/**
 * Matched-target proof under a `REPEATABLE READ` snapshot, with two real connections. Connection A opens a
 * transaction and reads the language, so its snapshot holds the row; connection B then deletes the row and commits.
 * An update on A changes no row either way, and the package must tell the missing row (B deleted it) from an existing
 * unchanged one by reading the latest committed state, not A's snapshot.
 */
final class LanguageCoreMatchedTargetConcurrencyIntegrationTest extends MariaDbTestCase
{
    private const LANGUAGE_ID = 9201;
    private const CODE = 'zxs';
    private const NAME = 'ZX Snapshot';

    private PDO $connectionA;
    private PDO $connectionB;
    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectionB = $this->pdo;
        $this->connectionA = IntegrationDatabase::another();
        $this->guard = new RetainedRootGuard();
        $this->guard->register($this->connectionA);
        $this->connectionA->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        try {
            // MariaDB 11.8 raises error 1020 instead of reading a changed row; the stale-read case needs it off.
            $this->connectionA->exec('SET SESSION innodb_snapshot_isolation = OFF');
        } catch (\PDOException) {
            // Not a MariaDB with that variable: nothing to switch off.
        }

        $this->removeFixture();
        $this->connectionB->prepare('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (?, ?, ?, 1)')->execute([self::LANGUAGE_ID, self::NAME, self::CODE]);
        $this->connectionB->prepare("INSERT INTO maa_language_core_language_settings (language_id, direction) VALUES (?, 'ltr')")->execute([self::LANGUAGE_ID]);
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        // The decision comes from the root's authentic receipt (recorded on return and on throw), never from
        // `inTransaction()`: with an unconfirmed handback the workload session is disposed of and its end confirmed before
        // any destructive cleanup, else the cleanup is skipped (the disposable instance is left to the orchestration).
        if (isset($this->guard) && !$this->guard->cleanupPermitted()) {
            return;
        }
        if (isset($this->connectionB)) {
            $this->removeFixture();
        }

        parent::tearDown();
    }

    public function test_a_language_deleted_by_another_transaction_is_reported_missing_not_matched(): void
    {
        $this->inRoot(function (): void {
            $this->snapshotRead('SELECT name FROM maa_language_core_languages WHERE id = ' . self::LANGUAGE_ID);
            $this->deleteLanguageOnOtherConnection();

            self::assertFalse((new PdoLanguageRepository($this->connectionA))->updateName(self::LANGUAGE_ID, self::NAME));
        });
    }

    public function test_a_settings_row_deleted_by_another_transaction_is_reported_missing_not_matched(): void
    {
        $this->inRoot(function (): void {
            $this->snapshotRead('SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);
            $this->connectionB->exec('DELETE FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);

            self::assertFalse((new PdoLanguageSettingsRepository($this->connectionA))->updateIcon(self::LANGUAGE_ID, null));
        });
    }

    public function test_an_existing_unchanged_language_is_still_a_match_inside_the_snapshot_transaction(): void
    {
        $this->inRoot(function (): void {
            $this->snapshotRead('SELECT name FROM maa_language_core_languages WHERE id = ' . self::LANGUAGE_ID);

            self::assertTrue((new PdoLanguageRepository($this->connectionA))->updateName(self::LANGUAGE_ID, self::NAME));
            self::assertTrue((new PdoLanguageSettingsRepository($this->connectionA))->updateIcon(self::LANGUAGE_ID, null));
        });
    }

    /** The Host's root: the transaction is opened by the shared owner (a raw caller transaction is refused). */
    private function inRoot(callable $work): void
    {
        $root = $this->owner()->newTransaction();
        $this->guard->run($root, $work);

        $receipt = $root->settlement();
        self::assertSame(TransactionAttemptHostActionEnum::None, $receipt?->hostAction, 'the root must hand the connection back before it is used again');
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $receipt->transactionOutcome);
        self::assertFalse($this->connectionA->inTransaction());
    }

    private function owner(): PdoMatchedMutationOwner
    {
        return LanguageCoreMatchedMutations::for($this->connectionA)->owner();
    }

    /** The snapshot read is trusted Host work: it runs inside the owner's `hostWork` boundary and confirms its cursor close. */
    private function snapshotRead(string $sql): void
    {
        $row = $this->owner()->hostWork(function () use ($sql): mixed {
            $statement = $this->connectionA->query($sql);
            self::assertNotFalse($statement);
            $row = $statement->fetch();
            self::assertTrue($statement->closeCursor(), 'the cursor of the trusted read must be confirmed closed');

            return $row;
        });
        self::assertNotFalse($row, 'connection A must see the row so that its snapshot holds it');
    }

    private function deleteLanguageOnOtherConnection(): void
    {
        $this->connectionB->exec('DELETE FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);
        $this->connectionB->exec('DELETE FROM maa_language_core_languages WHERE id = ' . self::LANGUAGE_ID);
    }

    private function removeFixture(): void
    {
        $this->connectionB->exec('DELETE FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);
        $this->connectionB->exec("DELETE FROM maa_language_core_languages WHERE id = " . self::LANGUAGE_ID . " OR code = '" . self::CODE . "'");
    }
}
